<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use DateTimeImmutable;
use OCA\Mcp\Access\Excluding\Events\{EventExclusionIdentity, EventExclusionRule, EventRuleDocument, EventRuleRegistry, OccurrenceExclusionIdentity, OccurrenceRecurrenceId};
use PHPUnit\Framework\Attributes\DataProvider;

/** Real EX codec, snapshot and split gate: protection may change after creation and before the conditional old PUT. */
final class SeriesSplitPolicyRefreshTest extends SeriesSplitWriteCase {
	/** @return iterable<string, array{?string, bool}> New personal series/RID protection, with the expected stop decision. */
	public static function changes(): iterable {
		yield 'whole series' => [null, true];
		yield 'RID before cut remains untouched' => ['2026-03-23T08:00:00Z', false];
		yield 'RID at cut would migrate' => [SeriesSplitCalendars::CUT, true];
		yield 'RID after cut would migrate' => ['2026-04-13T07:00:00Z', true];
	}

	/** @param string|null $rid Newly protected original occurrence, or whole series. @param bool $stops Whether it would migrate. @return void Readmission reads a different complete snapshot, never the one carried by the original preparation. */
	#[DataProvider('changes')]
	public function testNewProtectionIsReadBetweenTheTwoWrites(?string $rid, bool $stops): void {
		$preparedPolicy = $this->original->policy;
		self::assertNotNull($preparedPolicy); self::assertFalse($preparedPolicy->excludesSeries('alice', 'alice', 'split'));
		$this->afterNewRead = function () use ($rid): void { $this->protect(EventExclusionIdentity::personal('alice', 'split'), $rid); };
		$item = self::json($result = $this->runSplit());
		self::assertNotEmpty($this->gateSnapshots, 'The actual native-policy gate must have received a current snapshot');
		self::assertNotSame($preparedPolicy, $this->gateSnapshots[0]);
		self::assertSame([], $preparedPolicy->applicableOccurrenceIds('alice', 'alice', 'split'), 'The earlier immutable snapshot is not rewritten');
		if ($stops) {
			self::assertTrue($result['isError']); self::assertSame('partial', $item['splitReceipt']['status']);
			self::assertSame('accepted', $item['splitReceipt']['newSeries']['write']);
			self::assertSame('verified', $item['splitReceipt']['newSeries']['readback']);
			self::assertSame('notAttempted', $item['splitReceipt']['oldSeries']['write']);
			self::assertTrue($item['splitReceipt']['detailsOmitted']); self::assertArrayNotHasKey('split', $item);
			self::assertArrayNotHasKey('uid', $item['splitReceipt']['newSeries']);
			self::assertSame($this->original->vcalendar->serialize(), $this->store->objects[1]['split.ics']['data']);
			self::assertCount(1, $this->dav->calls);
		} else {
			self::assertSame('applied', $item['splitReceipt']['status']); self::assertCount(2, $this->dav->calls);
			self::assertSame($this->truncated->serialize(), $this->store->objects[1]['split.ics']['data']);
			self::assertCount(1, $this->gateSnapshots[0]->applicableOccurrenceIds('alice', 'alice', 'split'));
		}
	}

	/** @return void An unreadable replacement policy is unavailable and cannot be treated as the previous empty snapshot. */
	public function testUnreadableCurrentPolicyStopsWithoutOriginalLookupOrLeak(): void {
		$this->afterNewRead = function (): void { $this->eventPolicyRaw = '{broken'; };
		$item = self::json($result = $this->runSplit());
		self::assertTrue($result['isError']); self::assertSame('partial', $item['splitReceipt']['status']);
		self::assertSame('notAttempted', $item['splitReceipt']['oldSeries']['write']);
		self::assertTrue($item['splitReceipt']['detailsOmitted']); self::assertArrayNotHasKey('split', $item);
		self::assertSame(0, $this->sourceReads); self::assertCount(1, $this->dav->calls);
		self::assertStringNotContainsString('broken', json_encode($result));
	}

	/** @return void Owner-qualified administrative protection uses the fresh native owner, even when the actor is a sharee. */
	public function testNewAdminRuleForTheSharedOwnerStopsTheSecondPut(): void {
		$this->prepareFixture(true);
		$this->afterNewRead = function (): void { $this->protect(EventExclusionIdentity::administrative('common', 'split', 'bob'), null); };
		$item = self::json($this->runSplit());
		self::assertSame('partial', $item['splitReceipt']['status']); self::assertTrue($item['splitReceipt']['detailsOmitted']);
		self::assertSame('notAttempted', $item['splitReceipt']['oldSeries']['write']); self::assertCount(1, $this->dav->calls);
		self::assertTrue($this->gateSnapshots[0]->excludesSeries('alice', 'bob', 'split'));
	}

	/** @param EventExclusionIdentity $base Exact original policy identity. @param string|null $rid Original instant when this is one occurrence. @return void Replace only the test's official-config boundary, using the real strict document codec. */
	private function protect(EventExclusionIdentity $base, ?string $rid): void {
		$identity = $rid === null ? $base : new OccurrenceExclusionIdentity($base, OccurrenceRecurrenceId::instant(new DateTimeImmutable($rid)));
		$this->eventPolicyRaw = (new EventRuleDocument(EventRuleRegistry::calendar()))->encode([new EventExclusionRule(str_repeat('a', 32), $identity, 1)], []);
	}
}
