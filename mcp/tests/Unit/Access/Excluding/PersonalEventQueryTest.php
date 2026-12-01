<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Access\Excluding;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\PersonalEventQuery;
use PHPUnit\Framework\TestCase;

/** N5 is enforced before a personal native reader is called, without broad reads followed by slicing. */
final class PersonalEventQueryTest extends TestCase {
	/** @return void Inclusive limits accept 50 rows, page 10000, 100 Unicode characters and exactly 90 days. */
	public function testUpperBoundsAndNativeOffsetAreExplicit(): void {
		$from = new DateTimeImmutable('2026-01-01T00:00:00Z');
		$query = new PersonalEventQuery($from, $from->modify('+90 days'), 10000, 50, str_repeat('é', 100));
		self::assertSame(499950, $query->offset());
		self::assertSame(50, $query->pageSize);
		self::assertSame(str_repeat('é', 100), $query->search);
	}

	/** @return void Pagination and query bounds are strict, never silently enlarged, clipped or retried. */
	public function testOutOfBoundsQueriesAreRejected(): void {
		$from = new DateTimeImmutable('2026-01-01T00:00:00Z');
		foreach ([[0, 50, ''], [10001, 50, ''], [1, 0, ''], [1, 51, ''], [1, 50, str_repeat('é', 101)],
			[1, 50, "invalid\xff"], [1, 50, "secret\0query"]] as [$page, $size, $search]) {
			try {
				new PersonalEventQuery($from, $from->modify('+1 day'), $page, $size, $search);
				self::fail('Unbounded native query accepted');
			} catch (InvalidArgumentException $error) { self::assertSame('Invalid personal event query', $error->getMessage()); }
		}
	}

	/** @return void Empty, reversed or over-90-day windows fail before any native query. */
	public function testInvalidWindowsAreRejected(): void {
		$from = new DateTimeImmutable('2026-01-01T00:00:00Z');
		foreach ([$from, $from->modify('-1 second'), $from->modify('+90 days +1 second'), $from->modify('+90 days +1 microsecond')] as $to) {
			try {
				new PersonalEventQuery($from, $to);
				self::fail('Invalid calendar window accepted');
			} catch (InvalidArgumentException $error) { self::assertSame('Invalid personal event query', $error->getMessage()); }
		}
	}

	/** @return void UTC instants govern the bound even if the two inputs use different timezone offsets. */
	public function testEquivalentInstantsDoNotCreateAnExtraWindow(): void {
		$this->expectException(InvalidArgumentException::class);
		new PersonalEventQuery(new DateTimeImmutable('2026-01-01T00:00:00Z'), new DateTimeImmutable('2026-01-01T01:00:00+01:00'));
	}
}
