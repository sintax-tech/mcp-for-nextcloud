<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Integration\DavRecurrenceCapacity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Exact native finite indexing boundaries, not a numeric COUNT shortcut; unexpected read failures stay closed. */
final class RecurrenceCapacityTest extends TestCase {
	/** English source reasons, never native exception text. */
	public const LIMIT = 'Nextcloud cannot store this series within its native recurrence expansion limit. Reduce the finite series or add exclusions before confirming.';
	/** Other native read failures cannot become an allow. */
	public const UNAVAILABLE = 'Nextcloud recurrence validation is unavailable. No event was written; try again later.';

	/** @return iterable<string, array{string, string, bool}> Native pin, serialized object and exact accept/reject expectation. */
	public static function cases(): iterable {
		foreach (['34', '35'] as $major) {
			foreach (RecurrenceCapacityCases::boundaries() as $name => [$data, $nc34, $nc35]) {
				yield 'NC' . $major . ': ' . $name => [$major, $data, $major === '34' ? $nc34 : $nc35];
			}
		}
	}

	/** @param string $major Native pin. @param string $data Proposed bytes. @param bool $accepted Exact native result. @return void The real adapter uses the pinned native indexing method unchanged. */
	#[DataProvider('cases')]
	public function testExactNativeBoundary(string $major, string $data, bool $accepted): void {
		Translator::reset();
		$reader = PinnedRecurrenceIndex::reader($major);
		$calls = [];
		$adapter = RecurrenceCapacityDoubles::adapter(static function (string $bytes) use ($reader, &$calls): array {
			$calls[] = $bytes;
			return $reader->getDenormalizedData($bytes);
		});
		try {
			$adapter->assertWritable('alice', $data);
			self::assertTrue($accepted, 'A native indexing overflow was admitted');
		} catch (CalendarException $refusal) {
			self::assertFalse($accepted, $refusal->getMessage());
			self::assertSame(self::LIMIT, $refusal->getMessage());
		}
		self::assertSame([$data], $calls, 'Read exactly the proposed object once, with no retries or persistence');
	}

	/** @return void A backend or read failure is not misreported as the known limit, and cannot authorize the write. */
	public function testUnexpectedNativeFailureIsUnavailable(): void {
		Translator::reset();
		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$logger->expects(self::once())->method('error')->with('MCP calendar: recurrence admission unavailable: {exception_class} (code {exception_code})',
			['app' => 'mcp', 'exception_class' => \RuntimeException::class, 'exception_code' => 0]);
		$adapter = RecurrenceCapacityDoubles::adapter(static function (): array { throw new \RuntimeException('private native detail'); }, $logger);
		$this->expectException(CalendarException::class);
		$this->expectExceptionMessage(self::UNAVAILABLE);
		$adapter->assertWritable('alice', RecurrenceCapacityCases::calendar('RRULE:FREQ=DAILY;COUNT=2'));
	}

	/** @return void Container resolution fails closed too, before an object can be dispatched. */
	public function testMissingNativeBackendIsUnavailable(): void {
		Translator::reset();
		$container = $this->createMock(ContainerInterface::class);
		$container->expects(self::exactly(2))->method('get')->willReturnCallback(static fn (string $id): object => $id === \Psr\Log\LoggerInterface::class
			? new \Psr\Log\NullLogger() : throw new \RuntimeException('backend absent'));
		$this->expectException(CalendarException::class);
		$this->expectExceptionMessage(self::UNAVAILABLE);
		(new DavRecurrenceCapacity($container))->assertWritable('alice', RecurrenceCapacityCases::calendar('RRULE:FREQ=DAILY;COUNT=2'));
	}
}
