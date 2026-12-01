<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\{EventRuleNativeContext, EventRuleNativePreparation, EventRulePreparations, EventRuleSelection, OccurrenceRecurrenceId, PersonalEventQuery, PersonalEventSelection, PersonalOccurrenceSelection};
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use PHPUnit\Framework\TestCase;

/** A closed native preparation registry composes Calendar without Access naming concrete module adapters. */
final class EventRulePreparationsTest extends TestCase {
	/** @return void Only the selected family performs a native read; returned facts retain the exact actor/UID/RID and native owner. */
	public function testClosedRegistryDispatchesExactlyOneFamily(): void {
		$series = $this->selection(); $rid = OccurrenceRecurrenceId::date('20261201'); $occurrence = new PersonalOccurrenceSelection($series, $rid);
		foreach ([$series, $occurrence] as $selection) {
			$context = new EventRuleNativeContext('alice', 'native-owner', 'uid', $selection instanceof PersonalOccurrenceSelection ? $rid : null, true);
			$providers = [];
			foreach (['series', 'occurrence'] as $family) {
				$provider = $this->createMock(EventRuleNativePreparation::class); $provider->method('family')->willReturn($family);
				if ($family === $selection->family()) { $provider->expects(self::once())->method('prepare')->with('alice', $selection)->willReturn($context); }
				else { $provider->expects(self::never())->method('prepare'); }
				$providers[] = $provider;
			}
			self::assertSame($context, (new EventRulePreparations($providers))->prepare('alice', $selection));
		}
	}

	/** @return void Unknown/duplicate registered families and absent requested families never fall back to series. */
	public function testUnknownDuplicateOrMissingFamilyFailsClosed(): void {
		foreach ([['unknown'], ['series', 'series'], []] as $families) {
			$providers = [];
			foreach ($families as $family) {
				$provider = $this->createMock(EventRuleNativePreparation::class); $provider->method('family')->willReturn($family); $provider->expects(self::never())->method('prepare'); $providers[] = $provider;
			}
			try { (new EventRulePreparations($providers))->prepare('alice', $this->selection()); self::fail('Incomplete or ambiguous registry accepted'); }
			catch (PolicyUnavailable $error) { self::assertNull($error->getPrevious()); }
		}
	}

	/** @return void A native adapter cannot return another actor/UID or the wrong RID granularity while claiming successful preparation. */
	public function testDivergentNativeContextFailsClosed(): void {
		$rid = OccurrenceRecurrenceId::date('20261201');
		foreach ([new EventRuleNativeContext('bob', 'owner', 'uid', null, false), new EventRuleNativeContext('alice', 'owner', 'other', null, false),
			new EventRuleNativeContext('alice', 'owner', 'uid', $rid, false)] as $context) {
			$provider = $this->createMock(EventRuleNativePreparation::class); $provider->method('family')->willReturn('series'); $provider->method('prepare')->willReturn($context);
			try { (new EventRulePreparations([$provider]))->prepare('alice', $this->selection()); self::fail('Divergent native facts accepted'); }
			catch (PolicyUnavailable $error) { self::assertNull($error->getPrevious()); }
		}
		$provider = $this->createMock(EventRuleNativePreparation::class); $provider->method('family')->willReturn('occurrence');
		$provider->method('prepare')->willReturn(new EventRuleNativeContext('alice', 'owner', 'uid', OccurrenceRecurrenceId::date('20261202'), false));
		$this->expectException(PolicyUnavailable::class);
		(new EventRulePreparations([$provider]))->prepare('alice', new PersonalOccurrenceSelection($this->selection(), $rid));
	}

	/** @return void Native denial stays uniform; unknown native failures never leak details through previous exceptions. */
	public function testPreparationFailuresAreSanitizedWithoutFallback(): void {
		foreach ([new InvalidArgumentException('private-uid'), new \RuntimeException('private-owner')] as $error) {
			$provider = $this->createMock(EventRuleNativePreparation::class); $provider->method('family')->willReturn('series'); $provider->expects(self::once())->method('prepare')->willThrowException($error);
			try { (new EventRulePreparations([$provider]))->prepare('alice', $this->selection()); self::fail('Native failure admitted'); }
			catch (InvalidArgumentException|PolicyUnavailable $caught) {
				self::assertSame($error instanceof InvalidArgumentException, $caught instanceof InvalidArgumentException);
				self::assertNull($caught->getPrevious()); self::assertStringNotContainsString('private', $caught->getMessage());
			}
		}
	}

	/** @return PersonalEventSelection Exact N5 source. */
	private function selection(): PersonalEventSelection {
		return new PersonalEventSelection('personal', 'event.ics', 'uid', new PersonalEventQuery(new DateTimeImmutable('2026-12-01T00:00:00Z'), new DateTimeImmutable('2026-12-02T00:00:00Z')));
	}
}
