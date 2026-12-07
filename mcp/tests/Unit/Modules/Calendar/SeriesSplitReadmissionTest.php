<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Modules\Calendar\Failures\{CalendarArgumentException, CalendarException};
use OCA\Mcp\Modules\Calendar\Locating\StoredEvent;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarMessages;
use PHPUnit\Framework\Attributes\DataProvider;

/** No permission lease spans the two writes; a new UID never bypasses an original protected identity. */
final class SeriesSplitReadmissionTest extends SeriesSplitWriteCase {
	/** @return iterable<string, array{?string}> An absent or different native session cannot start a write. */
	public static function sessions(): iterable { yield 'absent' => [null]; yield 'different' => ['bob']; }

	/** @param string|null $uid Current native session. @return void No PUT occurs before a verified actor. */
	#[DataProvider('sessions')]
	public function testInitialSessionMustMatchTheExplicitActor(?string $uid): void {
		$this->actorSession = $uid; $this->expectException(CalendarException::class);
		try { $this->runSplit(); } finally { self::assertSame([], $this->steps); $this->assertNoWrites(); }
	}

	/** @return iterable<string, array{string}> Every cumulative grant remains independently revocable. */
	public static function grants(): iterable {
		foreach (['edit', 'create', 'recurrence', 'series.split'] as $grant) { yield $grant => [$grant]; }
	}

	/** @param string $grant Grant revoked after the new readback. @return void The new result is partial, the old write is not attempted, and hidden references/forecasts/counts are omitted. */
	#[DataProvider('grants')]
	public function testRevocationBetweenWritesStopsTheOldPut(string $grant): void {
		$this->afterNewRead = function () use ($grant): void { $this->allowed = array_values(array_diff($this->allowed, [$grant])); };
		$this->assertStoppedAndRedacted();
	}

	/** @return iterable<string, array{string}> Policy, scope, session and collection identity changes. */
	public static function changes(): iterable {
		foreach (['policy', 'scope', 'session', 'owner', 'exclusion'] as $change) { yield $change => [$change]; }
	}

	/** @param string $change Current admission that changes. @return void Fail closed and retain the actual first-write outcome without leaking protected data. */
	#[DataProvider('changes')]
	public function testChangedAdmissionStopsTheSecondWrite(string $change): void {
		$this->afterNewRead = function () use ($change): void {
			switch ($change) {
				case 'policy': $this->unreadable = true; break;
				case 'scope': $this->scope->restrict('calendar', []); break;
				case 'session': $this->actorSession = 'bob'; break;
				case 'owner': $this->store->calendars[self::ALICE][0]['ownerPrincipal'] = self::BOB; break;
				case 'exclusion': $this->protected = true; break;
			}
		};
		$this->assertStoppedAndRedacted();
	}

	/** @return void A concurrent state change prevents truncation but leaves the actor entitled to investigate the surviving new series. */
	public function testConcurrentEtagChangeKeepsTheNewSeriesReferences(): void {
		$this->afterNewRead = function (): void {
			$this->store->applyUpdate(1, 'split.ics', str_replace('Weekly', 'Concurrent', $this->original->vcalendar->serialize()));
		};
		$item = self::splitResult($result = $this->runSplit());
		self::assertTrue($result['isError']); self::assertSame('partial', $item['splitReceipt']['status']);
		self::assertFalse($item['splitReceipt']['detailsOmitted']);
		self::assertSame('new-split', $item['splitReceipt']['newSeries']['uid']);
		self::assertSame('new-split.ics', $item['splitReceipt']['newSeries']['uri']);
		self::assertSame($this->store->objects[1]['new-split.ics']['etag'], $item['splitReceipt']['newSeries']['etag']);
		self::assertSame('notAttempted', $item['splitReceipt']['oldSeries']['write']);
		self::assertArrayHasKey('split', $item); self::assertCount(1, $this->dav->calls);
		self::assertStringContainsString('Concurrent', $this->store->objects[1]['split.ics']['data']);
	}

	/** @return iterable<string, array{bool}> Another client may purge or trash the original after the new write. */
	public static function deletionStates(): iterable { yield 'purged' => [false]; yield 'trashed' => [true]; }

	/** @param bool $trashed The old row remains as trash. @return void Absence of the old object is a state change and cannot hide the still-visible new series. */
	#[DataProvider('deletionStates')]
	public function testDeletedOriginalKeepsTheSurvivingNewReference(bool $trashed): void {
		$this->afterNewRead = function () use ($trashed): void {
			if ($trashed) { $this->store->objects[1]['split.ics']['deleted'] = true; }
			else { unset($this->store->objects[1]['split.ics']); }
		};
		$item = self::splitResult($this->runSplit());
		self::assertSame('partial', $item['splitReceipt']['status']); self::assertFalse($item['splitReceipt']['detailsOmitted']);
		self::assertSame('new-split', $item['splitReceipt']['newSeries']['uid']);
		self::assertSame('new-split.ics', $item['splitReceipt']['newSeries']['uri']);
		self::assertSame('verified', $item['splitReceipt']['newSeries']['readback']);
		self::assertSame('notAttempted', $item['splitReceipt']['oldSeries']['write']); self::assertCount(1, $this->dav->calls);
	}

	/** @return void A missing original must not turn a newly private guest-visible copy into a disclosed reference. */
	public function testDeletedOriginalDoesNotOverrideTheNewObjectsClassification(): void {
		$this->prepareFixture(true);
		$this->afterNewRead = function (): void {
			unset($this->store->objects[3]['split.ics']);
			$copy = SeriesSplitCalendars::read($this->store->objects[3]['new-split.ics']['data']);
			SeriesSplitCalendars::master($copy)->CLASS = 'PRIVATE';
			$this->store->applyUpdate(3, 'new-split.ics', $copy->serialize());
		};
		$this->assertStoppedAndRedacted();
	}

	/** @return iterable<string, array{string}> Syntax is independent of any stored series or exclusion state. */
	public static function malformed(): iterable {
		foreach (['invalid', '', '2026-02-30', '2026-03-30T09:00:00'] as $value) { yield $value => [$value]; }
	}

	/** @param string $selector Invalid public selector. @return void Syntax fails before the native object or exclusion proof can be consulted. */
	#[DataProvider('malformed')]
	public function testMalformedSelectorDoesNotReadTheOriginal(string $selector): void {
		$this->expectException(CalendarArgumentException::class);
		try {
			$this->readmission->check($this->source, $this->original, $this->truncated, $this->context,
				['calendar' => self::PERSONAL, 'uid' => 'split', 'splitFrom' => $selector], 'alice');
		} finally { self::assertSame(0, $this->sourceReads); self::assertSame([], $this->gateCalls); $this->assertNoWrites(); }
	}

	/** @return iterable<string, array{bool}> A stale or missing object must be indistinguishable behind the exclusion gate. */
	public static function hiddenOriginals(): iterable { yield 'stale' => [false]; yield 'missing' => [true]; }

	/** @param bool $missing Original UID is absent. @return void The closed/protected gate wins before object existence or ETag can produce a specific refusal. */
	#[DataProvider('hiddenOriginals')]
	public function testExclusionPrecedesOriginalLookupAndEtag(bool $missing): void {
		$this->protected = true; $document = clone $this->original->vcalendar;
		if ($missing) { SeriesSplitCalendars::master($document)->UID = 'absent'; }
		$before = new StoredEvent($this->original->id, $this->original->uri, 'stale', $document);
		$this->expectException(CalendarException::class); $this->expectExceptionMessage(CalendarMessages::notFound());
		try {
			$this->readmission->check($this->source, $before, $this->truncated, $this->context,
				['calendar' => self::PERSONAL, 'uid' => $missing ? 'absent' : 'split', 'splitFrom' => SeriesSplitCalendars::CUT], 'alice');
		} finally { self::assertSame(0, $this->sourceReads); $this->assertNoWrites(); }
	}

	/** @return void Native index admission may fail after creation without withdrawing the actor's right to inspect that creation. */
	public function testIndexCapacityChangeKeepsTheCreatedSeriesVisible(): void {
		$this->afterNewRead = function (): void { $this->narrowIndex = true; };
		$item = self::splitResult($this->runSplit());
		self::assertSame('partial', $item['splitReceipt']['status']); self::assertFalse($item['splitReceipt']['detailsOmitted']);
		self::assertSame('new-split', $item['splitReceipt']['newSeries']['uid']);
		self::assertSame('notAttempted', $item['splitReceipt']['oldSeries']['write']);
		self::assertSame(1, $this->indexReads); self::assertCount(1, $this->dav->calls);
	}

	/** @return void The recheck uses the original source identity and prepared bytes, without making another partition or forecast. */
	public function testOriginalUidAndEtagStillIdentifyTheReadmission(): void {
		$this->runSplit(true);
		self::assertSame([['actor' => 'alice', 'owner' => 'alice', 'uid' => 'split']], $this->gateCalls);
		self::assertCount(1, $this->capacityCalls);
		self::assertSame($this->truncated->serialize(), $this->capacityCalls[0][0]);
		self::assertSame($this->original->vcalendar->serialize(), $this->capacityCalls[0][1]);
		self::assertSame([self::ALICE], $this->capacityCalls[0][2]);
		self::assertTrue($this->capacityCalls[0][3]);
		self::assertSame($this->original->etag, $this->dav->calls[1][1][2]);
	}

	/** @return void Revalidation does not turn a shared-calendar confirmation request into permission. */
	public function testSharedConfirmationIsRequiredByTheRestrictedReadmission(): void {
		$this->prepareFixture(true); $this->expectException(CalendarException::class);
		$this->readmission->check($this->source, $this->original, $this->truncated, $this->context,
			['calendar' => self::TEAM, 'uid' => 'split', 'splitFrom' => SeriesSplitCalendars::CUT, 'confirm_shared' => false], 'alice');
	}

	/** @return void Partials preserve observed write/read states but no longer disclose UID, URI, ETag, RID, guests or migrated counts. */
	private function assertStoppedAndRedacted(): void {
		$item = self::splitResult($result = $this->runSplit());
		self::assertTrue($result['isError']);
		self::assertSame('partial', $item['splitReceipt']['status']);
		self::assertSame('accepted', $item['splitReceipt']['newSeries']['write']);
		self::assertSame('verified', $item['splitReceipt']['newSeries']['readback']);
		self::assertSame('notAttempted', $item['splitReceipt']['oldSeries']['write']);
		self::assertTrue($item['splitReceipt']['detailsOmitted']);
		self::assertArrayNotHasKey('split', $item);
		foreach (['newSeries', 'oldSeries'] as $side) {
			foreach (['uid', 'uri', 'etag'] as $key) { self::assertArrayNotHasKey($key, $item['splitReceipt'][$side]); }
		}
		self::assertCount(1, $this->dav->calls);
		self::assertStringNotContainsString('private policy failure', json_encode($result));
	}
}
