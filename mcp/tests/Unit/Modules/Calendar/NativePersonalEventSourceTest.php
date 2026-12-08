<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\{PersonalEventPointer, PersonalEventQuery, PersonalEventSelection};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Calendar\Integration\NativePersonalEventSource;
use OCP\{IUser, IUserSession};
use PHPUnit\Framework\TestCase;
use Sabre\CalDAV\Backend\BackendInterface;
use Sabre\CalDAV\Calendar;
use Sabre\DAV\{Server, SimpleCollection};
use Sabre\DAV\Auth\Plugin as AuthPlugin;

/** Request shaping/denial tests; real Nextcloud ACL/CLASS proof remains an integration gate. */
final class NativePersonalEventSourceTest extends TestCase {
	/** @return void Only an actor-pinned GET can supply original ICS and a native owner independent of a sharee. */
	public function testRereadUsesGetAndRetainsOriginalComponents(): void {
		[$source, $selection] = $this->fixture(200, $this->ics());
		$snapshot = $source->read('alice', $selection);
		self::assertSame('native-owner', $snapshot->ownerId);
		self::assertSame('UTC', $snapshot->timezone->getName());
		self::assertSame('secret-uid', (string)$snapshot->calendar->VEVENT->UID);
		self::assertTrue(isset($snapshot->calendar->VEVENT->RRULE), 'must not substitute expanded search results');
		self::assertSame('kept', (string)$snapshot->calendar->VEVENT->{'X-PRIVATE-TEST'});
	}

	/** @return void UTC objects never ask malformed collection timezone metadata to resolve. */
	public function testUtcReadIgnoresUnresolvableCollectionTimezone(): void {
		[$source, $selection] = $this->fixture(200, $this->ics(), "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VTIMEZONE\r\nTZID:Private/Unknown\r\nEND:VTIMEZONE\r\nEND:VCALENDAR\r\n");
		self::assertSame('UTC', $source->read('alice', $selection)->timezone->getName());
	}

	/** @return void Rule admission never persists a guessed UTC RID when original floating metadata is unresolved. */
	public function testFloatingReadFailsOnlyForTheSelectedIndeterminateObject(): void {
		[$source, $selection] = $this->fixture(200, str_replace('20260101T120000Z', '20260101T120000', $this->ics()), 'PRIVATE INVALID TIMEZONE');
		$this->expectException(\OCA\Mcp\Modules\Calendar\Integration\FloatingTimezoneUnavailable::class);
		$source->read('alice', $selection);
	}

	/** @return void An owner's saved locator is reread by exact GET without inventing a query or searching by UID. */
	public function testSavedPointerUsesTheSameNativeAclReadWithoutAQuery(): void {
		[$source] = $this->fixture(200, $this->ics());
		$snapshot = $source->readPointer('alice', new PersonalEventPointer('shared', 'event.ics'), 'secret-uid');
		self::assertSame('native-owner', $snapshot->ownerId);
		self::assertSame('secret-uid', (string)$snapshot->calendar->VEVENT->UID);
	}

	/** @return void A forged actor is rejected before constructing any native server or reading content. */
	public function testForeignActorIsRefusedBeforeAnyNativeRead(): void {
		$session = $this->session();
		$source = new NativePersonalEventSource(static function (): Server { self::fail('Foreign actor reached native source'); }, $session);
		$this->expectException(InvalidArgumentException::class);
		$source->read('bob', $this->selection());
	}

	/** @return void Native denied/missing statuses have the same generic refusal, without raw body or previous. */
	public function testNativeDenialDoesNotEchoPrivateDetails(): void {
		foreach ([401, 403, 404, 410] as $status) {
			[$source, $selection] = $this->fixture($status, 'SECRET EVENT PRIVATE DATE');
			try { $source->read('alice', $selection); self::fail('Native refusal ignored'); }
			catch (InvalidArgumentException $error) {
				self::assertSame('Event selection unavailable', $error->getMessage());
				self::assertNull($error->getPrevious());
			}
		}
	}

	/** @return void A replaced object at the same URI cannot admit the previously selected UID. */
	public function testFreshUidMismatchIsRefused(): void {
		[$source, $selection] = $this->fixture(200, str_replace('secret-uid', 'replacement-uid', $this->ics()));
		$this->expectException(InvalidArgumentException::class);
		$source->read('alice', $selection);
	}

	/** @return void Failed/invalid native data cannot be treated as a missing exclusion or leaked through exceptions. */
	public function testIndeterminateReadIsUnavailableWithoutPrivateExceptionChain(): void {
		foreach ([[503, 'SECRET EVENT'], [200, 'SECRET NOT ICALENDAR']] as [$status, $body]) {
			[$source, $selection] = $this->fixture($status, $body);
			try { $source->read('alice', $selection); self::fail('Indeterminate read accepted'); }
			catch (PolicyUnavailable $error) {
				self::assertNull($error->getPrevious());
				self::assertStringNotContainsString('SECRET', $error->getMessage());
			}
		}
	}

	/** @return PersonalEventSelection Exact selected object and a one-day native window. */
	private function selection(): PersonalEventSelection {
		return new PersonalEventSelection('shared', 'event.ics', 'secret-uid',
			new PersonalEventQuery(new DateTimeImmutable('2026-01-01T00:00:00Z'), new DateTimeImmutable('2026-01-02T00:00:00Z')));
	}

	/** @return IUserSession Enabled native session, independent of every requested target. */
	private function session(): IUserSession {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$user->method('isEnabled')->willReturn(true);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		return $session;
	}

	/** @param int $status Native response. @param string $body Native response body, never an error message input.
	 * @param string|null $timezone Native metadata, not a client-selected zone.
	 * @return array{NativePersonalEventSource,PersonalEventSelection} No production app or storage backend is mocked here.
	 */
	private function fixture(int $status, string $body, ?string $timezone = null): array {
		$auth = new class extends AuthPlugin {
			/** @param string|null $principal Exact session principal. @return void */
			public function setCurrentPrincipal(?string $principal): void { $this->currentPrincipal = $principal; }
		};
		$calendar = new Calendar($this->createMock(BackendInterface::class),
			['id' => 1, 'uri' => 'shared', 'principaluri' => 'principals/users/native-owner'] + ($timezone === null ? [] : ['{urn:ietf:params:xml:ns:caldav}calendar-timezone' => $timezone]));
		$tree = new Server([new SimpleCollection('calendars', [new SimpleCollection('alice', [$calendar])])]);
		$server = $this->createMock(Server::class);
		$server->tree = $tree->tree;
		$server->method('getBaseUri')->willReturn('/');
		$server->method('getPlugin')->with('auth')->willReturn($auth);
		$server->expects(self::once())->method('invokeMethod')->willReturnCallback(function ($request, $response, $send) use ($status, $body, $auth): void {
			self::assertSame('GET', $request->getMethod());
			self::assertSame('/calendars/alice/shared/event.ics', $request->getUrl());
			self::assertSame('principals/users/alice', $auth->getCurrentPrincipal());
			self::assertFalse($send);
			$response->setStatus($status);
			$response->setBody($body);
		});
		return [new NativePersonalEventSource(static fn (): Server => $server, $this->session()), $this->selection()];
	}

	/** @return string Original recurring object, with metadata that an expanded search must not replace. */
	private function ics(): string {
		return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//MCP test//EN\r\nBEGIN:VEVENT\r\nUID:secret-uid\r\nDTSTART:20260101T120000Z\r\nRRULE:FREQ=DAILY;COUNT=2\r\nX-PRIVATE-TEST:kept\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
	}
}
