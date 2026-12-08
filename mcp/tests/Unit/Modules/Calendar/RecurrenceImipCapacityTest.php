<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Modules\Calendar\Integration\ImipRecurrenceCapacity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Sabre\VObject\Reader;
use Sabre\VObject\Recur\MaxInstancesExceededException;

/** The native message significance and IMip last-occurrence reader determine the invitation-specific boundary. */
final class RecurrenceImipCapacityTest extends TestCase {
	/** @return iterable<string, array{string, string, string|null, bool, int}> Pin, after/before bytes, acceptance and last-occurrence reads. */
	public static function cases(): iterable {
		foreach (['34', '35'] as $major) {
			foreach ([3499, 3500] as $count) {
				yield 'NC' . $major . ' COUNT ' . $count => [$major, self::invited('RRULE:FREQ=DAILY;COUNT=' . $count), null, $count < 3500, 1];
			}
			yield 'NC' . $major . ' infinite' => [$major, self::invited('RRULE:FREQ=DAILY'), null, true, 1];
			yield 'NC' . $major . ' exclusion makes COUNT 3500 fit' => [$major, self::invited("RRULE:FREQ=DAILY;COUNT=3500\nEXDATE;VALUE=DATE:20260102"), null, true, 1];
			$before = self::invited('RRULE:FREQ=DAILY;COUNT=3500');
			$after = str_replace('END:VEVENT', "BEGIN:VALARM\r\nACTION:DISPLAY\r\nTRIGGER:-PT15M\r\nDESCRIPTION:Reminder\r\nEND:VALARM\r\nEND:VEVENT", $before);
			yield 'NC' . $major . ' only reminder' => [$major, $after, $before, $major === '35', $major === '34' ? 1 : 0];
			yield 'NC' . $major . ' no attendee' => [$major, RecurrenceCapacityCases::calendar('RRULE:FREQ=DAILY;COUNT=3500'), null, true, 0];
		}
	}

	/** @param string $major Pin. @param string $after Proposed bytes. @param string|null $before Stored bytes. @param bool $accepted Native last-occurrence success. @param int $reads Significant mailto messages only. @return void No delivery is invoked and caller-owned data stays unchanged. */
	#[DataProvider('cases')]
	public function testNativeInvitationCapacity(string $major, string $after, ?string $before, bool $accepted, int $reads): void {
		$reader = PinnedRecurrenceIndex::imipReader($major);
		$service = new class($reader) {
			/** Number of native last-occurrence reads. */
			public int $called = 0;
			/** @param object $reader Verbatim native read method. */
			public function __construct(private object $reader) {}
			/** @param \Sabre\VObject\Component\VCalendar $calendar Native generated message. @return int Last occurrence of the message. */
			public function getLastOccurrence($calendar): int { ++$this->called; return $this->reader->getLastOccurrence($calendar); }
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(static fn (string $name): object => match ($name) {
			'OCA\\DAV\\CalDAV\\TipBroker' => PinnedTipBrokers::create($major),
			'OCA\\DAV\\CalDAV\\Schedule\\IMipService' => $service,
			default => throw new \RuntimeException('Unexpected service ' . $name),
		});
		$new = Reader::read($after);
		$unchanged = $new->serialize();
		try {
			(new ImipRecurrenceCapacity($container))->assertReadable($new, $before === null ? null : Reader::read($before), ['mailto:alice@example.invalid']);
			self::assertTrue($accepted, 'A significant native message exceeded the IMip reader cap');
		} catch (MaxInstancesExceededException) { self::assertFalse($accepted); }
		self::assertSame($reads, $service->called);
		self::assertSame($unchanged, $new->serialize());
	}

	/** @param string $rule Native recurrence. @return string Series with an organizer and one already known internal guest. */
	private static function invited(string $rule): string {
		return str_replace('DTSTAMP:', "SUMMARY:Capacity\r\nORGANIZER:mailto:alice@example.invalid\r\nATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:bob@example.invalid\r\nDTSTAMP:", RecurrenceCapacityCases::calendar($rule));
	}
}
