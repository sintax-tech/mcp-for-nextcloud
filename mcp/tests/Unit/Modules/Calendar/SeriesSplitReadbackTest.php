<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use PHPUnit\Framework\Attributes\DataProvider;

/** Full-document evidence tolerates only the native delivery annotation, never another participant or imported field. */
final class SeriesSplitReadbackTest extends SeriesSplitWriteCase {
	/** @return void Readback uses the independently stored ETag, not the proposal or the PUT's response. */
	public function testObservedEtagComesFromTheReadPort(): void {
		$this->store->applyCreate(1, $this->context->uri, $this->context->series->serialize());
		$this->store->objects[1][$this->context->uri]['etag'] = '"independent-observed-etag"';
		$read = $this->readback->read($this->source, $this->context->uri, $this->context->uid, $this->context->series, false, 'alice');
		self::assertSame(['readback' => 'verified', 'etag' => '"independent-observed-etag"'], $read);
	}

	/** @return iterable<string, array{bool, string, string}> Delivery parameter, participant reply and unrelated extension parameter. */
	public static function mutations(): iterable {
		yield 'requested status only' => [true, 'status', 'verified'];
		yield 'suppressed status is a difference' => [false, 'status', 'different'];
		yield 'partstat is not a delivery annotation' => [true, 'partstat', 'different'];
		yield 'extension status parameter is not stripped' => [true, 'extension', 'different'];
		yield 'other event UID is not trusted' => [true, 'uid', 'different'];
	}

	/** @param bool $notify Scheduling opt-in. @param string $mutation Independent readback mutation. @param string $expected Evidence state. @return void A detached comparison preserves both the proposed document and all imported components. */
	#[DataProvider('mutations')]
	public function testOnlyRequestedNativeSchedulingStatusIsProjected(bool $notify, string $mutation, string $expected): void {
		$proposal = clone $this->context->series;
		$proposal->VEVENT->add('ORGANIZER', 'mailto:alice@example.invalid');
		$proposal->VEVENT->add('ATTENDEE', 'mailto:bob@example.invalid', ['PARTSTAT' => 'ACCEPTED']);
		$proposal->VEVENT->add('X-KEEP', 'imported', ['SCHEDULE-STATUS' => 'original']);
		$original = $proposal->serialize(); $observed = clone $proposal;
		switch ($mutation) {
			case 'status': $observed->VEVENT->ATTENDEE['SCHEDULE-STATUS'] = '1.2'; break;
			case 'partstat': $observed->VEVENT->ATTENDEE['PARTSTAT'] = 'DECLINED'; break;
			case 'extension': $observed->VEVENT->{'X-KEEP'}['SCHEDULE-STATUS'] = 'changed'; break;
			case 'uid': $observed->VEVENT->UID = 'unrelated'; break;
		}
		$this->store->applyCreate(1, $this->context->uri, $observed->serialize());
		$read = $this->readback->read($this->source, $this->context->uri, $this->context->uid, $proposal, $notify, 'alice');
		self::assertSame($expected, $read['readback']); self::assertSame($original, $proposal->serialize());
		self::assertStringNotContainsString('BEGIN:VCALENDAR', json_encode($read));
	}

	/** @return iterable<string, array{string}> A private series is hidden and a confidential one is only busy for its sharee. */
	public static function classes(): iterable { yield 'PRIVATE' => ['PRIVATE']; yield 'CONFIDENTIAL' => ['CONFIDENTIAL']; }

	/** @param string $class Native visibility changed after creation. @return void No reference, recipient or migrated count escapes a non-FULL readback. */
	#[DataProvider('classes')]
	public function testHiddenOrBusyReadbackRedactsTheEntireReceipt(string $class): void {
		$this->prepareFixture(true);
		$this->afterCreate = function () use ($class): void {
			$copy = clone $this->context->series; $copy->VEVENT->CLASS = $class;
			$this->store->applyUpdate(3, $this->context->uri, $copy->serialize());
		};
		$item = self::splitResult($result = $this->runSplit());
		self::assertTrue($result['isError']); self::assertSame('partial', $item['splitReceipt']['status']);
		self::assertTrue($item['splitReceipt']['detailsOmitted']); self::assertArrayNotHasKey('split', $item);
		self::assertArrayNotHasKey('uid', $item['splitReceipt']['newSeries']);
		self::assertArrayNotHasKey('etag', $item['splitReceipt']['newSeries']);
		self::assertCount(1, $this->dav->calls);
	}
}
