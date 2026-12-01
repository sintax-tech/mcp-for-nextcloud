<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventRuleDocument, EventRuleRegistry, EventRuleSnapshot, OccurrenceExclusionIdentity, OccurrenceRecurrenceId};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\{OccurrenceExclusionGuard, OccurrenceRecurrenceIdReader};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Reader;

/** Direct native components obey the same original RID and actor/owner denial as expanded list occurrences. */
final class OccurrenceExclusionGuardTest extends TestCase {
	/** @return iterable<string,array{string,string,string,bool}> Denials never grant another participant or another native owner. */
	public static function scopes(): iterable {
		yield 'personal actor' => ['personal', 'alice', 'owner', true];
		yield 'another participant' => ['personal', 'bob', 'owner', false];
		yield 'shared common native owner' => ['common', 'sharee', 'owner', true];
		yield 'unrelated common owner' => ['common', 'sharee', 'other-owner', false];
		yield 'global copy without organizer' => ['scheduled', 'bob', 'unrelated-owner', true];
		yield 'series protects direct override' => ['series', 'alice', 'owner', true];
		yield 'DATE does not match native instant' => ['date', 'alice', 'owner', false];
	}

	/** @return void A moved override is checked by its original RID without altering native bytes or projecting private policy. */
	#[DataProvider('scopes')]
	public function testDirectMovedOverrideUsesTheOperationSnapshot(string $kind, string $actor, string $owner, bool $denied): void {
		$event = Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//MCP//Exclusion guard//EN\r\nBEGIN:VEVENT\r\nUID:private-uid\r\nDTSTAMP:20270101T000000Z\r\nRECURRENCE-ID:20270316T130000Z\r\nDTSTART:20270318T170000Z\r\nDTEND:20270318T180000Z\r\nSUMMARY:Hidden appointment\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n")->VEVENT;
		$before = $event->serialize();
		$base = $kind === 'scheduled' ? EventExclusionIdentity::administrative('scheduled', 'private-uid', null)
			: ($kind === 'common' ? EventExclusionIdentity::administrative('common', 'private-uid', 'owner') : EventExclusionIdentity::personal('alice', 'private-uid'));
		$rid = $kind === 'date' ? OccurrenceRecurrenceId::date('20270316') : OccurrenceRecurrenceId::instant(new DateTimeImmutable('2027-03-16T13:00:00Z'));
		$identity = $kind === 'series' ? $base : new OccurrenceExclusionIdentity($base, $rid);
		$raw = (new EventRuleDocument(EventRuleRegistry::calendar()))->encode([new EventExclusionRule(str_repeat('a', 32), $identity, 1)], []);
		try {
			(new OccurrenceExclusionGuard(new OccurrenceRecurrenceIdReader()))->assertAllowed(EventRuleSnapshot::fromRaw($raw), $actor, $owner, $event, new DateTimeZone('UTC'));
			self::assertFalse($denied, 'An excluded occurrence cannot reach a direct consumer');
		} catch (CalendarException $error) {
			self::assertTrue($denied);
			self::assertSame(CalendarException::notFound()->getMessage(), $error->getMessage());
			foreach (['private-uid', 'Hidden appointment', '20270316', 'alice', 'owner'] as $private) self::assertStringNotContainsString($private, $error->getMessage());
			self::assertNull($error->getPrevious());
		}
		self::assertSame($before, $event->serialize());
	}

	/** @return void Unreadable native occurrence identity cannot become an allowed component with an empty policy. */
	public function testMalformedOriginalRidFailsClosedWithoutPrivateExceptionChain(): void {
		$event = Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//MCP//Exclusion guard//EN\r\nBEGIN:VEVENT\r\nUID:private-uid\r\nDTSTART:20270318T170000Z\r\nRECURRENCE-ID:private-invalid-rid\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n")->VEVENT;
		try {
			(new OccurrenceExclusionGuard(new OccurrenceRecurrenceIdReader()))->assertAllowed(EventRuleSnapshot::fromRaw(null), 'alice', 'owner', $event, new DateTimeZone('UTC'));
			self::fail('Unknown native identity must close direct access');
		} catch (PolicyUnavailable $error) {
			self::assertNull($error->getPrevious());
			self::assertStringNotContainsString('private', $error->getMessage());
		}
	}
}
