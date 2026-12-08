<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use PHPUnit\Framework\Attributes\DataProvider;

/** Ordered effects and honest partial receipts over independent readbacks: every write is attempted at most once. */
final class SeriesSplitWriteTest extends SeriesSplitWriteCase {
	/** @return iterable<string, array{bool}> Both native scheduling opt-ins. */
	public static function switches(): iterable { yield 'suppressed' => [false]; yield 'requested' => [true]; }

	/** @param bool $notify Passed identically to both PUTs. @return void Only both accepted writes and both verified documents make an applied split. */
	#[DataProvider('switches')]
	public function testCreateReadbackRevalidationUpdateAndReadbackHaveOneFixedOrder(bool $notify): void {
		$before = $this->original->vcalendar->serialize(); $new = $this->context->series->serialize(); $old = $this->truncated->serialize();
		$result = $this->runSplit($notify); $item = self::splitResult($result); $receipt = $item['splitReceipt'];
		self::assertSame(['put-new', 'read-new', 'admit-old', 'put-old', 'read-old'], $this->steps);
		self::assertSame('applied', $receipt['status']);
		self::assertFalse($result['isError'] ?? false);
		self::assertSame(['put', 'update'], array_column($this->dav->calls, 0));
		self::assertSame(['personal', 'new-split.ics', $new, $notify], $this->dav->calls[0][1]);
		self::assertSame(['personal', 'split.ics', $this->original->etag, $old, $notify], $this->dav->calls[1][1]);
		foreach (['newSeries' => 'new-split.ics', 'oldSeries' => 'split.ics'] as $name => $uri) {
			self::assertSame('accepted', $receipt[$name]['write']); self::assertSame('verified', $receipt[$name]['readback']);
			self::assertSame($this->store->objects[1][$uri]['etag'], $receipt[$name]['etag']);
		}
		self::assertFalse($receipt['automaticRetry']);
		self::assertSame($this->context->newSeriesMessages, $item['split']['invitations']['newSeries']);
		self::assertSame($this->context->oldSeriesMessages, $item['split']['invitations']['oldSeries']);
		self::assertFalse($item['split']['invitations']['deliveryVerified']);
		self::assertSame($notify, $item['split']['invitations']['requested']);
		self::assertSame($before, $this->original->vcalendar->serialize());
		self::assertSame($new, $this->context->series->serialize());
		self::assertSame($old, $this->truncated->serialize());
	}

	/** @return iterable<string, array{int, string}> Definite client refusals versus ambiguous server failure. */
	public static function createFailures(): iterable { yield 'precondition' => [412, 'rejected']; yield 'server error' => [503, 'uncertain']; }

	/** @param int $status Native refusal. @param string $expected Aggregate result. @return void No readback, old PUT or automatic replacement UID can follow an unaccepted creation. */
	#[DataProvider('createFailures')]
	public function testCreateFailureStopsBeforeTheOldSeries(int $status, string $expected): void {
		$this->dav->failureFor['put'] = new CalendarException('private native details', $status);
		$item = self::splitResult($result = $this->runSplit());
		self::assertTrue($result['isError']); self::assertSame($expected, $item['splitReceipt']['status']);
		self::assertSame($expected, $item['splitReceipt']['newSeries']['write']);
		self::assertSame('notAttempted', $item['splitReceipt']['oldSeries']['write']);
		self::assertSame($status === 503 ? ['put-new', 'read-new'] : ['put-new'], $this->steps); self::assertCount(1, $this->dav->calls);
		self::assertArrayNotHasKey('new-split.ics', $this->store->objects[1]);
		self::assertStringNotContainsString('private native details', json_encode($result));
	}

	/** @return void A persisted new series plus lost response remains uncertain and cannot authorize truncation. */
	public function testLostCreateResponseDoesNotContinueOrClaimTheObjectAbsent(): void {
		$this->loseCreateResponse = true;
		$item = self::splitResult($this->runSplit());
		self::assertSame('uncertain', $item['splitReceipt']['status']);
		self::assertSame('uncertain', $item['splitReceipt']['newSeries']['write']);
		self::assertSame('verified', $item['splitReceipt']['newSeries']['readback']);
		self::assertSame($this->store->objects[1]['new-split.ics']['etag'], $item['splitReceipt']['newSeries']['etag']);
		self::assertArrayHasKey('new-split.ics', $this->store->objects[1]);
		self::assertSame(['put-new', 'read-new'], $this->steps); self::assertCount(1, $this->dav->calls);
	}

	/** @return iterable<string, array{string, string}> The proposal alone proves none of these observations. */
	public static function reads(): iterable {
		foreach (['missing', 'throw', 'deleted', 'invalid', 'wrong-uri', 'no-etag'] as $fault) { yield $fault => [$fault, 'unavailable']; }
		yield 'changed content' => ['different', 'different'];
	}

	/** @param string $fault First read fault. @param string $expected Evidence state. @return void Creation stays accepted, but no old PUT follows a missing or different first readback. */
	#[DataProvider('reads')]
	public function testUnverifiedNewReadbackStopsTheSecondWrite(string $fault, string $expected): void {
		$this->readFaults['new-split.ics'] = $fault;
		$item = self::splitResult($result = $this->runSplit());
		self::assertTrue($result['isError']); self::assertSame('partial', $item['splitReceipt']['status']);
		self::assertSame('accepted', $item['splitReceipt']['newSeries']['write']);
		self::assertSame($expected, $item['splitReceipt']['newSeries']['readback']);
		self::assertSame('notAttempted', $item['splitReceipt']['oldSeries']['write']);
		self::assertSame(['put-new', 'read-new'], $this->steps); self::assertCount(1, $this->dav->calls);
	}

	/** @return void The original ETag survives a race after revalidation and reaches the actual second PUT. */
	public function testConcurrentEditIsNotOverwrittenAfterTheRecheck(): void {
		$this->beforeUpdate = function (): void { $this->store->applyUpdate(1, 'split.ics', str_replace('Weekly', 'Concurrent edit', $this->original->vcalendar->serialize())); };
		$item = self::splitResult($result = $this->runSplit());
		self::assertTrue($result['isError']); self::assertSame('partial', $item['splitReceipt']['status']);
		self::assertSame('rejected', $item['splitReceipt']['oldSeries']['write']);
		self::assertSame('notRead', $item['splitReceipt']['oldSeries']['readback']);
		self::assertSame($this->original->etag, $this->dav->calls[1][1][2]);
		self::assertStringContainsString('Concurrent edit', $this->store->objects[1]['split.ics']['data']);
		self::assertCount(2, $this->dav->calls);
	}

	/** @return void An ambiguous second write never turns the accepted first result into complete success. */
	public function testLostUpdateResponseIsAnUncertainSplitWithoutRetry(): void {
		$this->loseUpdateResponse = true;
		$item = self::splitResult($result = $this->runSplit());
		self::assertTrue($result['isError']); self::assertSame('uncertain', $item['splitReceipt']['status']);
		self::assertSame('verified', $item['splitReceipt']['newSeries']['readback']);
		self::assertSame('uncertain', $item['splitReceipt']['oldSeries']['write']);
		self::assertSame('verified', $item['splitReceipt']['oldSeries']['readback']);
		self::assertSame($this->store->objects[1]['split.ics']['etag'], $item['splitReceipt']['oldSeries']['etag']);
		self::assertSame($this->truncated->serialize(), $this->store->objects[1]['split.ics']['data']);
		self::assertCount(2, $this->dav->calls);
	}

	/** @param string $fault Final read fault. @param string $expected Evidence state. @return void Accepted truncation with incomplete readback is still partial. */
	#[DataProvider('reads')]
	public function testUnverifiedOldReadbackIsPartial(string $fault, string $expected): void {
		$this->readFaults['split.ics'] = $fault;
		$item = self::splitResult($result = $this->runSplit());
		self::assertTrue($result['isError']); self::assertSame('partial', $item['splitReceipt']['status']);
		self::assertSame('accepted', $item['splitReceipt']['oldSeries']['write']);
		self::assertSame($expected, $item['splitReceipt']['oldSeries']['readback']);
		self::assertCount(2, $this->dav->calls);
	}
}
