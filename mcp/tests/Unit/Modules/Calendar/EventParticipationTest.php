<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Modules\Calendar\Reading\EventParticipation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Component\VCalendar;

/** Participation precedes calendar ownership for each effective occurrence. */
final class EventParticipationTest extends TestCase {
	/** @return iterable<string, array{bool, array<string, string>, ?string}> native event properties and the resulting state */
	public static function events(): iterable {
		yield 'organizer alias on shared calendar' => [false, ['ORGANIZER' => 'MAILTO:Alice+Home@example.invalid', 'ATTENDEE' => 'mailto:bob@example.invalid'], 'busy'];
		yield 'organizer principal' => [false, ['ORGANIZER' => 'principal:principals/users/Alice'], 'busy'];
		yield 'foreign organizer alone' => [true, ['ORGANIZER' => 'mailto:other@example.invalid'], 'not_participating'];
		yield 'principal is exact' => [true, ['ORGANIZER' => 'principal:principals/users/alice'], 'not_participating'];
		foreach (['ACCEPTED', 'TENTATIVE', 'NEEDS-ACTION'] as $partstat) {
			yield $partstat . ' on shared calendar' => [false, ['ATTENDEE;PARTSTAT=' . $partstat => 'mailto:alice@example.invalid'], 'busy'];
		}
		yield 'default participant state' => [false, ['ATTENDEE' => 'mailto:alice@example.invalid'], 'busy'];
		yield 'declined on own calendar' => [true, ['ATTENDEE;PARTSTAT=declined' => 'mailto:alice+home@example.invalid'], 'declined'];
		yield 'foreign address on own calendar' => [true, ['ATTENDEE' => 'mailto:alice@outside.invalid'], 'not_participating'];
		yield 'no participants on own calendar' => [true, [], 'busy'];
		yield 'no participants on shared calendar' => [false, [], 'shared_calendar'];
		yield 'transparent but accepted' => [true, ['TRANSP' => 'TRANSPARENT', 'ATTENDEE' => 'mailto:alice@example.invalid'], null];
		yield 'cancelled own event' => [true, ['STATUS' => 'CANCELLED'], null];
	}

	/**
	 * @param bool $owned whether the calendar belongs to this actor
	 * @param array<string, string> $fields occurrence properties, including parameterized keys
	 * @param string|null $expected busy, informative reason, or ignored
	 * @return void
	 */
	#[DataProvider('events')]
	public function testEffectiveOccurrence(bool $owned, array $fields, ?string $expected): void {
		$calendar = new VCalendar();
		$event = $calendar->add('VEVENT');
		foreach ($fields as $key => $value) {
			[$name, $parameter] = explode(';', $key, 2) + [1 => null];
			$event->add($name, $value, $parameter === null ? [] : ['PARTSTAT' => explode('=', $parameter, 2)[1]]);
		}
		$rule = new EventParticipation(['mailto:alice@example.invalid', 'mailto:alice+home@example.invalid'], 'principals/users/Alice');
		self::assertSame($expected, $rule->classify($event, $owned));
	}
}
