<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventRuleDocument, EventRuleIdentity, EventRuleRegistry, OccurrenceExclusionIdentity, OccurrenceRecurrenceId};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Tests\Unit\Tools\Calendar\CalendarTestCase;

/** Real list consumer filters actor/owner/UID/original RID before expansion limits and output metadata. */
final class ListEventsExclusionsTest extends CalendarTestCase {
	/** @return void An organizer's personal rule hides only their MCP, including a shared copy of the same UID. */
	public function testPersonalSchedulingIdentityDoesNotHideAnotherParticipantsCopy(): void {
		$ics = self::ics("UID:uid\nSUMMARY:Private scheduling title\nDTSTART:20260101T100000Z\nDTEND:20260101T110000Z\nORGANIZER:mailto:alice@example.test");
		$this->store->addObject(1, 'own.ics', $ics);
		$this->store->addObject(3, 'shared.ics', $ics);
		$this->store->addCalendar(self::BOB, 11, 'personal', self::BOB);
		$this->store->addObject(11, 'participant.ics', $ics);
		$this->rules([EventExclusionIdentity::personal('alice', 'uid')]);
		self::assertSame([], self::json($this->call('calendar_list_events', $this->window())));
		$bob = self::json($this->module->call('calendar_list_events', $this->window(), 'bob'));
		self::assertCount(1, $bob);
		self::assertSame('uid', $bob[0]['uid']);
	}

	/** @return void Common admin policy follows native owner, while global UID policy also covers copies without ORGANIZER. */
	public function testAdministrativeScopesDoNotGuessOwnershipFromTheActor(): void {
		$ics = self::ics("UID:uid\nSUMMARY:Same UID\nDTSTART:20260101T100000Z\nDTEND:20260101T110000Z");
		$this->store->addObject(1, 'own.ics', $ics);
		$this->store->addObject(3, 'shared.ics', $ics);
		$this->rules([EventExclusionIdentity::administrative('common', 'uid', 'bob')]);
		$items = self::json($this->call('calendar_list_events', $this->window()));
		self::assertSame([self::PERSONAL], array_column($items, 'calendar'));
		$this->rules([EventExclusionIdentity::administrative('scheduled', 'uid', null)]);
		self::assertSame([], self::json($this->call('calendar_list_events', $this->window())));
	}

	/** @return void Hidden occurrences do not consume the native 500 cap, returned length or truncation metadata. */
	public function testOccurrenceFilteringPrecedesThePerSeriesLimit(): void {
		$this->store->addObject(1, 'large.ics', self::ics("UID:hourly\nDTSTART:20260101T000000Z\nDTEND:20260101T001000Z\nRRULE:FREQ=HOURLY;COUNT=502"));
		$identities = [];
		foreach ([0, 1, 2] as $hour) {
			$identities[] = new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('alice', 'hourly'),
				OccurrenceRecurrenceId::instant((new DateTimeImmutable('2026-01-01T00:00:00Z'))->modify('+' . $hour . ' hours')));
		}
		$this->rules($identities);
		$result = $this->call('calendar_list_events', ['calendar' => self::PERSONAL, 'from' => '2026-01-01', 'to' => '2026-02-01']);
		self::assertCount(499, self::json($result));
		self::assertCount(1, $result['content']);
	}

	/** @return void Native collection timezone governs floating RID equality, not a server/display UTC assumption. */
	public function testFloatingOccurrenceMatchesTheNativeCollectionTimezone(): void {
		$this->store->calendars[self::ALICE][0]['timezone'] = new DateTimeZone('America/Sao_Paulo');
		$this->store->addObject(1, 'floating.ics', self::ics("UID:floating\nDTSTART:20260101T100000\nDTEND:20260101T110000"));
		$this->rules([new OccurrenceExclusionIdentity(EventExclusionIdentity::personal('alice', 'floating'),
			OccurrenceRecurrenceId::instant(new DateTimeImmutable('2026-01-01T13:00:00Z')))]);
		self::assertSame([], self::json($this->call('calendar_list_events', $this->window())));
	}

	/** @return void A hidden whole series cannot trigger a native expansion limit or leak a truncation/count hint. */
	public function testExcludedWholeSeriesNeverReachesTheIterator(): void {
		$this->store->addObject(1, 'huge.ics', self::ics("UID:hidden\nDTSTART:20000101T000000Z\nDTEND:20000101T001000Z\nRRULE:FREQ=HOURLY"));
		$this->rules([EventExclusionIdentity::personal('alice', 'hidden')]);
		$result = $this->call('calendar_list_events', $this->window());
		self::assertSame([], self::json($result));
		self::assertCount(1, $result['content']);
	}

	/** @return void Corrupt policy closes even an empty native list, rather than answering empty as an apparent success. */
	public function testUnreadablePolicyClosesAnEmptyList(): void {
		$this->eventPolicyRaw = '{"v":999}';
		$this->expectException(PolicyUnavailable::class);
		$this->call('calendar_list_events', $this->window());
	}

	/** @param list<EventRuleIdentity> $identities Complete strict rules. @return void Current shared raw policy used by the normal repository. */
	private function rules(array $identities): void {
		$rules = [];
		foreach ($identities as $index => $identity) { $rules[] = new EventExclusionRule(sprintf('%032x', $index + 1), $identity, 1); }
		$this->eventPolicyRaw = (new EventRuleDocument(EventRuleRegistry::calendar()))->encode($rules, []);
	}

	/** @return array<string,string> Published MCP window, independent of N5's separate native selection bounds. */
	private function window(): array { return ['from' => '2026-01-01', 'to' => '2026-01-03']; }
}
