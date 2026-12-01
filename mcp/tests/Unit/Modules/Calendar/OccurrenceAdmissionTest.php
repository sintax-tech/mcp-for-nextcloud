<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Modules\Calendar\Failures\{CalendarArgumentException, CalendarException};
use PHPUnit\Framework\Attributes\DataProvider;

/** Occurrence admission is additional to the published edit grant, never an expansion of old textual permissions. */
final class OccurrenceAdmissionTest extends OccurrenceEditingCase {
	/** @return void The existing tool names the selector and declares its independent argument grant. */
	public function testSelectorIsPublishedOnTheExistingUpdateTool(): void {
		$definition = \OCA\Mcp\Modules\Calendar\Tools\UpdateEvent::definition()->toArray();
		$properties = (array)$definition['inputSchema']['properties'];
		self::assertSame('calendar_update_event', $definition['name']);
		self::assertArrayHasKey('recurrenceId', $properties);
		self::assertSame('string', $properties['recurrenceId']['type']);
		self::assertSame('occurrence.edit', $definition['argumentGrants']['recurrenceId']);
	}
	/** @return void The two optional inputs use one naming convention, preserve published names and expose exactly the approved own-answer enum. */
	public function testSelectedInputsHaveIndependentGrantsAndKeepThePublishedSchema(): void {
		$definition = \OCA\Mcp\Modules\Calendar\Tools\UpdateEvent::definition()->toArray();
		$schema = $definition['inputSchema'];
		$properties = (array)$schema['properties'];
		foreach (['recurrenceId', 'participationStatus'] as $argument) {
			self::assertArrayHasKey($argument, $properties);
			self::assertSame('string', $properties[$argument]['type']);
			self::assertSame('occurrence.edit', $definition['argumentGrants'][$argument]);
			self::assertNotContains($argument, $schema['required']);
		}
		self::assertSame(['NEEDS-ACTION', 'ACCEPTED', 'TENTATIVE', 'DECLINED'], $properties['participationStatus']['enum']);
		foreach (['allDay', 'timeZone', 'send_invitations', 'confirm_shared', 'recurrence'] as $published) {
			self::assertArrayHasKey($published, $properties);
		}
		self::assertSame('recurrence', $definition['argumentGrants']['recurrence']);
		self::assertStringContainsString('Original start', $properties['recurrenceId']['description']);
		self::assertStringContainsString('only your own', $properties['participationStatus']['description']);
		self::assertStringContainsString('Ordinary occurrence edits require organizer authority', $definition['description']);
	}
	/** @return iterable<string, array{string}> Each of the three operations is independently required. */
	public static function missingGrants(): iterable {
		foreach (['edit', 'recurrence', 'occurrence.edit'] as $operation) { yield $operation => [$operation]; }
	}

	/** @param string $operation Revoked permission. @return void Both phases refuse before any proposed component can be written. */
	#[DataProvider('missingGrants')]
	public function testEveryPermissionIsRequired(string $operation): void {
		$this->recurrenceGrants = array_values(array_diff($this->recurrenceGrants, [$operation]));
		foreach ([true, false] as $preview) {
			$this->refuses($this->arguments(['summary' => 'Denied']), 'calendar.' . $operation, $preview);
		}
	}

	/** @return void Revoking occurrence.edit after the plan refuses the effect and does not fall back to changing the master. */
	public function testPermissionIsRecheckedAfterPreview(): void {
		$args = $this->arguments(['summary' => 'Do not apply']);
		$this->approval->preview('calendar_update_event', $this->writeHandlers['calendar_update_event'], $args, 'alice');
		$this->recurrenceGrants = ['edit', 'recurrence'];
		$this->refuses($args, 'calendar.occurrence.edit', false);
	}

	/** @return void The existing master text edit remains available with no recurrence or occurrence permission. */
	public function testPublishedMasterTextEditDoesNotAcquireNewRequirements(): void {
		$this->recurrenceGrants = [];
		$item = self::json($this->call('calendar_update_event', ['calendar' => self::PERSONAL, 'uid' => 'occurrences', 'summary' => 'Series text']));
		self::assertSame('Series text', $item['summary']);
		self::assertSame('Series text', (string)$this->master($this->stored())->SUMMARY);
		self::assertCount(2, $this->stored()->select('VEVENT'));
	}

	/** @return void A selector can never be combined with a change of the whole recurrence set. */
	public function testOccurrenceAndSeriesArgumentsAreNotMixed(): void {
		foreach ([true, false] as $preview) {
			$this->refuses($this->arguments(['summary' => 'No', 'recurrence' => ['frequency' => 'DAILY', 'count' => 2]]),
				'recurrence', $preview);
		}
	}

	/** @return void Even the owner cannot impersonate a different organizer; an attendee can only use a native own-PARTSTAT path. */
	public function testCalendarOwnerCannotEditAnInvitedOccurrenceOrganizedByAnotherUser(): void {
		$this->seed("ORGANIZER:mailto:bob@example.invalid\nATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:alice@example.invalid\n");
		foreach ([true, false] as $preview) {
			$this->refuses($this->arguments(['summary' => 'Not my invitation']), 'organizer', $preview);
		}
	}

	/** @return void An imported invitation without an organizer is ambiguous, not a permission to take over the event. */
	public function testInvitedEventWithNoOrganizerDoesNotBecomeTheOwnersEvent(): void {
		$this->seed("ATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:bob@example.invalid\n");
		$this->refuses($this->arguments(['summary' => 'No implicit organizer']), 'organizer', false);
	}

	/** @return void Excluded and nonexistent original identities are missing, even when a moved exception starts at that time. */
	public function testExcludedAndMovedStartAreNotNewOccurrenceIdentities(): void {
		foreach (['2026-04-06T07:00:00Z', '2026-03-24T11:00:00Z'] as $id) {
			foreach ([true, false] as $preview) {
				$this->refuses($this->arguments(['recurrenceId' => $id, 'summary' => 'Missing']), 'not found', $preview);
			}
		}
	}

	/** @return void ETag admission is checked again on the entire object before the single conditional PUT. */
	public function testConcurrentChangeAfterPreviewWins(): void {
		$args = $this->arguments(['summary' => 'Stale']);
		$plan = $this->approval->preview('calendar_update_event', $this->writeHandlers['calendar_update_event'], $args, 'alice');
		$winner = str_replace('SUMMARY:Master', 'SUMMARY:External winner', $this->store->objects[1]['occurrences.ics']['data']);
		$this->store->applyUpdate(1, 'occurrences.ics', $winner);
		$this->refuses($args + ['etag' => $plan['etag']], 'etag', false);
		self::assertSame('External winner', (string)$this->master($this->stored())->SUMMARY);
	}

	/**
	 * @param array<string, mixed> $arguments Attempted selected-instance write.
	 * @param string $reason Stable English source fragment identifying the intended refusal.
	 * @param bool $preview Preview or effect path.
	 * @return void Both the DAV call list and stored bytes stay unchanged after the refusal.
	 */
	private function refuses(array $arguments, string $reason, bool $preview): void {
		$before = $this->store->objects[1]['occurrences.ics'];
		try {
			$preview ? $this->approval->preview('calendar_update_event', $this->writeHandlers['calendar_update_event'], $arguments, 'alice')
				: $this->writeHandlers['calendar_update_event']->execute($arguments, 'alice');
			self::fail('Occurrence admission allowed the refused mutation');
		} catch (CalendarException | CalendarArgumentException $error) {
			self::assertStringContainsString($reason, $error->getMessage());
		}
		self::assertSame([], $this->dav->calls);
		self::assertSame($before, $this->store->objects[1]['occurrences.ics']);
	}
}
