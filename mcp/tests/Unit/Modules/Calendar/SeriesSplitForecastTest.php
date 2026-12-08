<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Integration\{DavInvitationForecast, NativeInvitationForecast, SchedulingAddresses};
use OCA\Mcp\Modules\Calendar\Locating\OccurrenceId;
use OCA\Mcp\Modules\Calendar\Presentation\RecurrenceMessages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\{LoggerInterface, NullLogger};

/** Both iTIP lists of the plan come from each pinned native broker, over clones, with nothing delivered. */
final class SeriesSplitForecastTest extends TestCase {
	/** @return void English source texts. */
	protected function setUp(): void { Translator::reset(); }

	/** @return iterable<string, array{string}> Both supported server pins. */
	public static function pins(): iterable {
		yield 'NC34' => ['34'];
		yield 'NC35' => ['35'];
	}

	/** @param string $major Pin. @return void New series ← absence and truncated old ← full old, each on its own UID and recipient. */
	#[DataProvider('pins')]
	public function testBothListsComeFromTheNativeBroker(string $major): void {
		[$old, $new, $stored] = $this->split();
		$forecast = new NativeInvitationForecast($this->container($major));
		$unchanged = [$old->serialize(), $new->serialize(), $stored->serialize()];
		$created = $forecast->messages($new, null, ['mailto:alice@example.invalid']);
		$truncated = $forecast->messages($old, $stored, ['mailto:alice@example.invalid']);
		self::assertSame($unchanged, [$old->serialize(), $new->serialize(), $stored->serialize()], 'The broker only ever sees clones');

		self::assertNotSame([], $created);
		foreach ($created as $message) {
			self::assertSame('fork-uid', $message['uid']);
			self::assertSame('REQUEST', $message['method']);
			self::assertSame('mailto:alice@example.invalid', $message['sender']);
			self::assertSame('mailto:bob@example.invalid', $message['recipient']);
			self::assertContains('series', $message['instances']);
			self::assertContains('2026-04-13T07:00:00Z', $message['instances']);
			self::assertTrue($message['significantChange']);
		}
		self::assertNotSame([], $truncated);
		foreach ($truncated as $message) {
			self::assertSame('split', $message['uid']);
			self::assertSame('mailto:bob@example.invalid', $message['recipient']);
			self::assertContains($message['method'], ['REQUEST', 'CANCEL']);
			self::assertNotContains('2026-04-13T07:00:00Z', $message['instances'], 'Migrated identities belong only to the new series');
			self::assertIsBool($message['significantChange']);
		}
	}

	/** @param string $major Pin. @return void A series without attendees yields two empty lists. */
	#[DataProvider('pins')]
	public function testSeriesWithoutAttendeesHasNoMessages(string $major): void {
		$calendar = SeriesSplitCalendars::read(SeriesSplitCalendars::weekly());
		$id = OccurrenceId::parse(SeriesSplitCalendars::CUT, SeriesSplitCalendars::master($calendar), $calendar, 'splitFrom');
		$split = SeriesPartitionTest::partition()->split($calendar, $id, 'fork-uid', new DateTimeImmutable('2026-03-10T12:00:00Z'));
		$forecast = new NativeInvitationForecast($this->container($major));
		self::assertSame([[], []], [$forecast->messages($split->new, null, ['mailto:alice@example.invalid']), $forecast->messages($split->old, $calendar, ['mailto:alice@example.invalid'])]);
	}

	/** @return void A RECURRENCE-ID in a zone is projected as its UTC instant, a DATE as its civil day; a floating value as written. */
	public function testIdentitiesAreProjectedAsInstantsOrDays(): void {
		$message = SeriesSplitCalendars::read(SeriesSplitCalendars::calendar("UID:split\nDTSTAMP:20260101T000000Z\nDTSTART;TZID=Europe/Berlin:20260316T090000\nSUMMARY:Master",
			"BEGIN:VEVENT\nUID:split\nDTSTAMP:20260101T000000Z\nRECURRENCE-ID;TZID=Europe/Berlin:20260413T090000\nDTSTART;TZID=Europe/Berlin:20260413T090000\nEND:VEVENT\n"
			. "BEGIN:VEVENT\nUID:split\nDTSTAMP:20260101T000000Z\nRECURRENCE-ID;TZID=America/Sao_Paulo:20260414T090000\nDTSTART;TZID=America/Sao_Paulo:20260414T090000\nEND:VEVENT\n"
			. "BEGIN:VEVENT\nUID:split\nDTSTAMP:20260101T000000Z\nRECURRENCE-ID;VALUE=DATE:20260415\nDTSTART;VALUE=DATE:20260415\nEND:VEVENT"));
		$broker = new class($message) {
			/** @param \Sabre\VObject\Component\VCalendar $message Generated message. */
			public function __construct(private \Sabre\VObject\Component\VCalendar $message) {}
			/** @param mixed ...$arguments Ignored. @return list<object> One native-shaped message. */
			public function parseEvent(mixed ...$arguments): array {
				return [(object)['uid' => 'split', 'method' => 'REQUEST', 'sender' => 'mailto:a@example.invalid', 'recipient' => 'mailto:b@example.invalid', 'message' => $this->message, 'significantChange' => true]];
			}
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($broker);
		$messages = (new NativeInvitationForecast($container))->messages($message, null, ['mailto:a@example.invalid']);
		self::assertSame(['series', '2026-04-13T07:00:00Z', '2026-04-14T12:00:00Z', '2026-04-15'], $messages[0]['instances']);
	}

	/** @param string $major Pin. @return void The plugin url-decodes each address before the broker; an encoded address would not recognize the organizer. */
	#[DataProvider('pins')]
	public function testAddressesAreDecodedLikeTheSchedulingPlugin(string $major): void {
		$addresses = SchedulingAddresses::native(['mailto:alice%40example.invalid', 'mailto:alice@example.invalid']);
		self::assertSame(['mailto:alice@example.invalid'], $addresses);
		[, $new] = $this->split();
		$forecast = new NativeInvitationForecast($this->container($major));
		self::assertNotSame([], $forecast->messages($new, null, $addresses));
		self::assertSame([], $forecast->messages($new, null, ['mailto:alice%40example.invalid']), 'The broker compares addresses exactly');
	}

	/** @param string $major Pin. @return void A guest invited only to a migrated exception leaves the old series: the broker cancels for them there. */
	#[DataProvider('pins')]
	public function testGuestOfAMigratedExceptionIsCancelledOnTheOldSeries(string $major): void {
		$stored = SeriesSplitCalendars::read(str_replace("SUMMARY:Future exception", "ATTENDEE;PARTSTAT=ACCEPTED:mailto:carol@example.invalid\r\nSUMMARY:Future exception", $this->invited()));
		$id = OccurrenceId::parse(SeriesSplitCalendars::CUT, SeriesSplitCalendars::master($stored), $stored, 'splitFrom');
		$split = SeriesPartitionTest::partition()->split($stored, $id, 'fork-uid', new DateTimeImmutable('2026-03-10T12:00:00Z'));
		$messages = (new NativeInvitationForecast($this->container($major)))->messages($split->old, $stored, ['mailto:alice@example.invalid']);
		$carol = array_values(array_filter($messages, static fn (array $message): bool => $message['recipient'] === 'mailto:carol@example.invalid'));
		self::assertCount(1, $carol);
		self::assertSame('CANCEL', $carol[0]['method']);
		self::assertTrue($carol[0]['significantChange']);
		self::assertSame('split', $carol[0]['uid']);
	}

	/** @return void Without attendees the port reads no native service at all. */
	public function testPortSkipsNativeReadsWithoutAttendees(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects(self::never())->method('get');
		self::assertSame([], (new DavInvitationForecast($container))->messages('alice', ['principals/users/alice'], SeriesSplitCalendars::weekly(), null));
	}

	/** @return void A native failure is unavailable, never an empty forecast. */
	public function testNativeFailureIsUnavailable(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(static fn (string $id): object => $id === LoggerInterface::class ? new NullLogger() : throw new \RuntimeException('native unavailable'));
		$this->expectException(CalendarException::class);
		$this->expectExceptionMessage(RecurrenceMessages::nativeCapacityUnavailable());
		(new DavInvitationForecast($container))->messages('alice', ['principals/users/alice'], $this->invited(), null);
	}

	/** @return array{\Sabre\VObject\Component\VCalendar, \Sabre\VObject\Component\VCalendar, \Sabre\VObject\Component\VCalendar} Old truncated, new and stored. */
	private function split(): array {
		$stored = SeriesSplitCalendars::read($this->invited());
		$id = OccurrenceId::parse(SeriesSplitCalendars::CUT, SeriesSplitCalendars::master($stored), $stored, 'splitFrom');
		$split = SeriesPartitionTest::partition()->split($stored, $id, 'fork-uid', new DateTimeImmutable('2026-03-10T12:00:00Z'));
		return [$split->old, $split->new, $stored];
	}

	/** @return string The weekly fixture organized by alice with bob invited on the master and on every override. */
	private function invited(): string {
		return str_replace("SUMMARY:", "ORGANIZER:mailto:alice@example.invalid\r\nATTENDEE;PARTSTAT=ACCEPTED:mailto:bob@example.invalid\r\nSUMMARY:", SeriesSplitCalendars::weekly());
	}

	/** @param string $major Pin. @return ContainerInterface Only the pinned broker; any other native service is unexpected. */
	private function container(string $major): ContainerInterface {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(static fn (string $name): object => match ($name) {
			'OCA\\DAV\\CalDAV\\TipBroker' => PinnedTipBrokers::create($major),
			default => throw new \RuntimeException('Unexpected service ' . $name),
		});
		return $container;
	}
}
