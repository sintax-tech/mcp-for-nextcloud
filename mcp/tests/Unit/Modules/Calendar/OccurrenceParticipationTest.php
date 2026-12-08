<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Modules\Calendar\Failures\{CalendarArgumentException, CalendarException};
use PHPUnit\Framework\Attributes\DataProvider;

/** An attendee can answer only for themselves on one occurrence; organizer-owned fields and SEQUENCE stay intact. */
final class OccurrenceParticipationTest extends OccurrenceEditingCase {
	/** @return iterable<string, array{mixed}> Values outside the deliberately restricted attendee-answer contract. */
	public static function invalidAnswers(): iterable {
		yield 'native delegation is outside this operation' => ['DELEGATED'];
		yield 'enum is case sensitive' => ['accepted'];
		yield 'empty answer' => [''];
		yield 'non-string answer' => [42];
	}

	/** @param mixed $answer Unsupported own answer. @return void Backend revalidation rejects invalid PARTSTAT before a DAV call, independently of schema filtering. */
	#[DataProvider('invalidAnswers')]
	public function testUnsupportedParticipationAnswerHasNoEffect(mixed $answer): void {
		$this->invitation();
		$before = $this->store->objects[1]['occurrences.ics'];
		$this->expectException(CalendarArgumentException::class);
		$this->expectExceptionMessage('participationStatus must be NEEDS-ACTION, ACCEPTED, TENTATIVE or DECLINED.');
		try {
			$this->writeHandlers['calendar_update_event']->execute($this->arguments(['participationStatus' => $answer]), 'alice');
		} finally {
			self::assertSame($before, $this->store->objects[1]['occurrences.ics']);
			self::assertSame([], $this->dav->calls);
		}
	}

	/** @return iterable<string, array{string}> Supported native participation answers. */
	public static function answers(): iterable {
		foreach (['NEEDS-ACTION', 'ACCEPTED', 'TENTATIVE', 'DECLINED'] as $answer) { yield $answer => [$answer]; }
	}

	/** @param string $answer Requested own PARTSTAT. @return void Only the actor's answer changes and native scheduling stays an explicit opt-in. */
	#[DataProvider('answers')]
	public function testAttendeeChangesOnlyTheirOwnPartstat(string $answer): void {
		$this->invitation();
		$before = $this->stored();
		$master = $this->master($before)->serialize();
		$other = array_values($before->select('VEVENT'))[1]->serialize();
		$item = self::json($this->call('calendar_update_event', $this->arguments(['participationStatus' => $answer, 'send_invitations' => true])));
		$after = $this->stored();
		self::assertSame($master, $this->master($after)->serialize());
		self::assertSame($other, array_values($after->select('VEVENT'))[1]->serialize());
		$selected = $this->override($after);
		$guests = array_values($selected->select('ATTENDEE'));
		self::assertCount(2, $guests);
		self::assertSame('mailto:alice@example.invalid', (string)$guests[0]);
		self::assertSame($answer, (string)$guests[0]['PARTSTAT']);
		self::assertSame('keep-own-parameter', (string)$guests[0]['X-CLIENT']);
		self::assertSame('NEEDS-ACTION', (string)$guests[1]['PARTSTAT']);
		self::assertSame('mailto:bob@example.invalid', (string)$selected->ORGANIZER);
		self::assertSame('7', (string)$selected->SEQUENCE, 'An attendee does not increment organizer-owned SEQUENCE');
		self::assertSame('20260301T000000Z', $selected->DTSTAMP->getValue());
		self::assertSame(self::RID, $item['recurrenceId']);
		self::assertTrue($item['scheduling']['requested']);
		self::assertCount(1, $this->dav->calls);
	}

	/** @return void Preview names the own status change and its native REPLY consequence, without implying organizer edits. */
	public function testPreviewExplainsTheParticipationReplyWithoutWriting(): void {
		$this->invitation();
		$before = $this->store->objects[1]['occurrences.ics'];
		$plan = $this->approval->preview('calendar_update_event', $this->writeHandlers['calendar_update_event'],
			$this->arguments(['participationStatus' => 'ACCEPTED', 'send_invitations' => true]), 'alice');
		self::assertSame('NEEDS-ACTION', $plan['participationStatusChange']['before']);
		self::assertSame('ACCEPTED', $plan['participationStatusChange']['after']);
		self::assertStringContainsString('reply', $plan['scheduling']['message']);
		$rendered = $this->module->renderPlan('calendar_update_event', $plan);
		self::assertStringContainsString('Your participation status', $rendered);
		self::assertStringContainsString('ACCEPTED', $rendered);
		self::assertSame($before, $this->store->objects[1]['occurrences.ics']);
		self::assertSame([], $this->dav->calls);
	}

	/** @return void A reply receipt names the organizer and its observed status; a suppressed answer does not reuse that status. */
	public function testReplyReceiptReadsTheOrganizerStatusAndSuppressionClearsHistoricalAttribution(): void {
		$this->invitation();
		$this->dav->schedule = static function (string $ics): string {
			$calendar = \Sabre\VObject\Reader::read($ics);
			foreach ($calendar->select('VEVENT') as $event) {
				if (!isset($event->{'RECURRENCE-ID'})) { $event->ORGANIZER['SCHEDULE-STATUS'] = '1.2;Observed reply status'; }
			}
			return $calendar->serialize();
		};
		$item = self::json($this->call('calendar_update_event', $this->arguments(['participationStatus' => 'ACCEPTED', 'send_invitations' => true])));
		self::assertSame('mailto:bob@example.invalid', $item['scheduling']['participants'][0]['email']);
		self::assertSame('1.2;Observed reply status', $item['scheduling']['participants'][0]['scheduleStatus']);
		$suppressed = self::json($this->call('calendar_update_event', $this->arguments(['participationStatus' => 'TENTATIVE', 'send_invitations' => false])));
		self::assertFalse($suppressed['scheduling']['requested']);
		self::assertNull($suppressed['scheduling']['participants'][0]['scheduleStatus']);
	}

	/** @return iterable<string, array{array<string, mixed>}> Mutations forbidden in the same RSVP request, even for an organizer. */
	public static function mixedChanges(): iterable {
		yield 'text' => [['summary' => 'Not allowed']];
		yield 'timing' => [['end' => '2026-03-30T09:00:00Z']];
		yield 'alarms' => [['alarms' => []]];
		yield 'guests' => [['attendees' => ['alice']]];
		yield 'series' => [['recurrence' => ['frequency' => 'DAILY', 'count' => 2]]];
	}

	/** @param array<string, mixed> $changes Another requested mutation. @return void No other change can hide inside an own-answer call. */
	#[DataProvider('mixedChanges')]
	public function testParticipationCannotBeMixedWithOtherMutations(array $changes): void {
		$this->invitation();
		$before = $this->store->objects[1]['occurrences.ics'];
		try {
			$this->writeHandlers['calendar_update_event']->execute($this->arguments($changes + ['participationStatus' => 'ACCEPTED']), 'alice');
			self::fail('An RSVP call was allowed to mutate unrelated fields');
		} catch (CalendarArgumentException $error) {
			self::assertStringContainsString('participationStatus', $error->getMessage());
		}
		self::assertSame($before, $this->store->objects[1]['occurrences.ics']);
		self::assertSame([], $this->dav->calls);
	}

	/** @return void An account not invited to the selected component cannot manufacture an ATTENDEE to answer with. */
	public function testNonAttendeeCannotAddTheirOwnAnswer(): void {
		$this->seed("ORGANIZER:mailto:bob@example.invalid\nATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:carla@example.invalid\n");
		$this->expectException(CalendarException::class);
		try {
			$this->writeHandlers['calendar_update_event']->execute($this->arguments(['participationStatus' => 'ACCEPTED']), 'alice');
		} finally {
			self::assertSame([], $this->dav->calls);
		}
	}

	/** @return void Missing identity is explained as missing, in both phases, without inviting a fabricated date. */
	public function testParticipationRequiresAnOriginalOccurrenceSelector(): void {
		$this->invitation();
		$args = ['calendar' => self::PERSONAL, 'uid' => 'occurrences', 'participationStatus' => 'ACCEPTED'];
		$before = $this->store->objects[1]['occurrences.ics'];
		foreach ([true, false] as $preview) {
			try {
				if ($preview) { $this->approval->preview('calendar_update_event', $this->writeHandlers['calendar_update_event'], $args, 'alice'); }
				else { $this->writeHandlers['calendar_update_event']->execute($args, 'alice'); }
				self::fail('An unselected participation change was admitted');
			} catch (CalendarArgumentException $error) {
				self::assertSame('participationStatus and occurrence edits need recurrenceId, the original start of the occurrence.', $error->getMessage());
				self::assertStringNotContainsString('Invalid ISO date', $error->getMessage());
			}
			self::assertSame($before, $this->store->objects[1]['occurrences.ics']);
			self::assertSame([], $this->dav->calls);
		}
	}

	/** @return iterable<string, array{bool, bool}> Effective organizer may be inherited or instance-specific, independently of scheduling opt-in. */
	public static function organizers(): iterable {
		foreach ([false, true] as $override) {
			foreach ([false, true] as $notify) { yield ($override ? 'override' : 'master') . ($notify ? ' notify' : ' suppressed') => [$override, $notify]; }
		}
	}

	/** @param bool $override Organizer belongs only to the selected override. @param bool $notify Native scheduling switch. @return void An organizer listed as ATTENDEE CHAIR cannot enter the attendee-only REPLY path. */
	#[DataProvider('organizers')]
	public function testOrganizerWhoIsAlsoAnAttendeeCannotAnswerThroughTheReplyPath(bool $override, bool $notify): void {
		$this->seed("ORGANIZER:mailto:" . ($override ? 'bob' : 'alice') . "@example.invalid\n"
			. "ATTENDEE;ROLE=CHAIR;PARTSTAT=ACCEPTED:mailto:alice@example.invalid\n"
			. "ATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:carla@example.invalid\n");
		if ($override) {
			$stored = new \OCA\Mcp\Modules\Calendar\Locating\StoredEvent(1, 'occurrences.ics', '"old"', $this->stored());
			$selected = (new \OCA\Mcp\Modules\Calendar\Locating\OccurrenceLocator())->find($stored, self::RID);
			$selected->event->ORGANIZER = 'mailto:ALICE@example.invalid';
			$stored->vcalendar->add($selected->event);
			$this->store->addObject(1, 'occurrences.ics', $stored->vcalendar->serialize());
		}
		$before = $this->store->objects[1]['occurrences.ics'];
		$args = $this->arguments(['participationStatus' => 'DECLINED', 'send_invitations' => $notify]);
		foreach ([true, false] as $preview) {
			try {
				if ($preview) { $this->approval->preview('calendar_update_event', $this->writeHandlers['calendar_update_event'], $args, 'alice'); }
				else { $this->writeHandlers['calendar_update_event']->execute($args, 'alice'); }
				self::fail('The organizer was admitted as an attendee-only reply');
			} catch (CalendarException $error) {
				self::assertSame('Only an attendee already present on the selected occurrence can change their own participationStatus.', $error->getMessage());
			}
			self::assertSame($before, $this->store->objects[1]['occurrences.ics']);
			self::assertSame([], $this->dav->calls);
		}
	}

	/** @return void A native invitation to the actor and a second attendee, with actor-owned custom attendee parameters. */
	private function invitation(): void {
		$this->seed("ORGANIZER:mailto:bob@example.invalid\n"
			. "ATTENDEE;PARTSTAT=NEEDS-ACTION;X-CLIENT=keep-own-parameter:mailto:alice@example.invalid\n"
			. "ATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:carla@example.invalid\n");
	}
}
