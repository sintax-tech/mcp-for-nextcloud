<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeZone;
use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\{PersonalEventPointer, PersonalEventSnapshot, PersonalEventSource};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Calendar\Integration\NativePersonalEventDescriptions;
use OCP\{IUser, IUserSession};
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Reader;

/** Own titles are reopened by exact saved locator, never searched globally by UID or inferred from absence. */
final class NativePersonalEventDescriptionsTest extends TestCase {
	/** @return void Every input ID is present in output; stale/no pointer is explicit unavailable without a title. */
	public function testExactPointersAndUnavailableEntriesPreserveAllInputKeys(): void {
		$source = $this->createMock(PersonalEventSource::class);
		$pointer = new PersonalEventPointer('shared', 'event.ics');
		$stale = new PersonalEventPointer('old', 'moved.ics');
		$source->expects(self::exactly(2))->method('readPointer')->willReturnCallback(function ($actor, $locator, $uid) use ($pointer): PersonalEventSnapshot {
			self::assertSame('alice', $actor);
			if ($locator !== $pointer) { throw new InvalidArgumentException('Event selection unavailable'); }
			self::assertSame('uid', $uid);
			$calendar = Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:uid\r\nSUMMARY:Private title\r\nDTSTART:20261201T120000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
			return new PersonalEventSnapshot('native-owner', $calendar, new DateTimeZone('UTC'));
		});
		$result = (new NativePersonalEventDescriptions($source, $this->session()))->describe('alice', [
			'one' => ['uid' => 'uid', 'pointer' => $pointer], 'two' => ['uid' => 'uid', 'pointer' => $stale], 'three' => ['uid' => 'uid', 'pointer' => null],
		]);
		self::assertSame(['one', 'two', 'three'], array_keys($result));
		self::assertSame(['available' => true, 'title' => 'Private title'], $result['one']);
		self::assertSame(['available' => false], $result['two']);
		self::assertSame(['available' => false], $result['three']);
	}

	/** @return void Enabled session, count and complete entry shape are checked before any native GET. */
	public function testForeignOversizeAndMalformedRequestsNeverReadContent(): void {
		$source = $this->createMock(PersonalEventSource::class);
		$source->expects(self::never())->method('readPointer');
		$reader = new NativePersonalEventDescriptions($source, $this->session());
		$entry = ['uid' => 'uid', 'pointer' => null];
		$tooMany = [];
		for ($i = 0; $i < 51; $i++) { $tooMany['mark-' . $i] = $entry; }
		foreach ([['bob', ['one' => $entry]], ['alice', $tooMany], ['alice', ['' => $entry]],
			['alice', ['one' => ['uid' => 'uid']]], ['alice', ['one' => $entry + ['owner' => 'bob']]]] as [$actor, $marks]) {
			try { $reader->describe($actor, $marks); self::fail('Invalid request reached native reader'); }
			catch (InvalidArgumentException) {}
		}
	}

	/** @return void An indeterminate native read is unavailable, rather than a false missing item or leaked exception. */
	public function testNativeFailureClosesTheWholeDescriptionResponse(): void {
		$source = $this->createMock(PersonalEventSource::class);
		$source->method('readPointer')->willThrowException(new \RuntimeException('private-title-uid-owner'));
		try {
			(new NativePersonalEventDescriptions($source, $this->session()))->describe('alice', ['one' => ['uid' => 'uid', 'pointer' => new PersonalEventPointer('private', 'event.ics')]]);
			self::fail('Indeterminate read became a missing item');
		} catch (PolicyUnavailable $error) {
			self::assertNull($error->getPrevious());
			self::assertStringNotContainsString('private-title', $error->getMessage());
		}
	}

	/** @return IUserSession Real request identity double; it does not authorize another UID. */
	private function session(): IUserSession {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$user->method('isEnabled')->willReturn(true);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		return $session;
	}
}
