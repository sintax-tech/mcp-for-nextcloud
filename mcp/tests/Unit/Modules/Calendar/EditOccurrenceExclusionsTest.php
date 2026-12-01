<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventRuleDocument, EventRuleRegistry, OccurrenceExclusionIdentity, OccurrenceRecurrenceId};
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use PHPUnit\Framework\Attributes\DataProvider;

/** Editing and cancellation admit the same selected original RID, without granting another protected occurrence. */
final class EditOccurrenceExclusionsTest extends OccurrenceEditingCase {
	/** @return void Both whole-event and selected-instance drafts carry admission policy forward into warning generation. */
	public function testPreparedWriteCarriesTheAdmissionSnapshot(): void {
		foreach ([[], ['recurrenceId' => self::RID]] as $scope) {
			$prepared = $this->writeHandlers['calendar_update_event']->prepare($scope + ['calendar' => self::PERSONAL, 'uid' => 'occurrences', 'summary' => 'One update'], 'alice');
			self::assertNotNull($prepared->before->policy);
		}
		self::assertSame([], $this->dav->calls);
	}

	/** @return iterable<string,array{string,bool}> Only another RID may coexist with an admitted one-instance edit. */
	public static function protections(): iterable {
		yield 'other RID' => ['other', false]; yield 'selected RID' => ['target', true]; yield 'series' => ['series', true];
	}

	/** @param string $kind Protected identity. @param bool $denied Whether both phases must close. @return void Fresh native original identity precedes preview and PUT. */
	#[DataProvider('protections')]
	public function testEditUsesSelectedRidAndSeries(string $kind, bool $denied): void {
		$base = EventExclusionIdentity::personal('alice', 'occurrences');
		$rid = OccurrenceRecurrenceId::instant(new DateTimeImmutable($kind === 'other' ? '2026-03-23T08:00:00Z' : self::RID));
		$identity = $kind === 'series' ? $base : new OccurrenceExclusionIdentity($base, $rid);
		$this->eventPolicyRaw = (new EventRuleDocument(EventRuleRegistry::calendar()))->encode([new EventExclusionRule(str_repeat('a', 32), $identity, 1)], []);
		$args = $this->arguments(['summary' => 'Selected edit']);
		$before = $this->store->objects[1]['occurrences.ics'];
		foreach ([true, false] as $preview) {
			try {
				if ($preview) {
					$plan = $this->approval->preview('calendar_update_event', $this->writeHandlers['calendar_update_event'], $args, 'alice');
					self::assertSame(self::RID, $plan['recurrenceId']);
					self::assertSame($before, $this->store->objects[1]['occurrences.ics']);
					self::assertSame([], $this->dav->calls);
				} else $this->approval->execute($this->writeHandlers['calendar_update_event'], $args, 'alice');
				self::assertFalse($denied);
			} catch (CalendarException $error) {
				self::assertTrue($denied);
				self::assertSame(CalendarException::notFound()->getMessage(), $error->getMessage());
			}
		}
		self::assertCount($denied ? 0 : 1, $this->dav->calls);
		if ($denied) self::assertSame($before, $this->store->objects[1]['occurrences.ics']);
	}
}
