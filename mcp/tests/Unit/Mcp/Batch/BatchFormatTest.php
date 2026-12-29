<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Mcp\Batch;

use OCA\Mcp\Mcp\Batch\{BatchClock, BatchMessages, BatchPlan, BatchReceipt};
use OCA\Mcp\Mcp\Confirmation\{PlanCard, PlanText, WriteCardResult};
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Tools\ToolModule;
use PHPUnit\Framework\TestCase;

/** The plan, receipt and time budget every batch tool shares. */
final class BatchFormatTest extends TestCase {
	/** @return void every item lands in one group, and whatever nobody recorded was not attempted */
	public function testEveryItemHasOneOutcome(): void {
		$receipt = new BatchReceipt(['a.png', 'b.png', 'c.png', "d\u{202E}.png"]);
		self::assertTrue($receipt->untouched());
		$receipt->applied(0, ['size' => 5]);
		$receipt->failed(1, 'The name is taken.');
		$receipt->uncertain(2, 'Check it.');
		$receipt->stop('The time ran out.');
		self::assertFalse($receipt->untouched());
		$data = $receipt->toArray(['title' => 'Report']);
		self::assertSame(['total' => 4, 'applied' => 1, 'failed' => 1, 'uncertain' => 1, 'not_attempted' => 1], $data['batch']);
		self::assertSame('1 of 4 done and verified, 1 failed, 1 uncertain, 1 not attempted. ' . BatchMessages::recovery(), $data['message']);
		self::assertSame([['index' => 0, 'label' => 'a.png', 'size' => 5]], $data['applied']);
		self::assertSame([['index' => 1, 'label' => 'b.png', 'reason' => 'The name is taken.']], $data['failed']);
		self::assertSame([['index' => 2, 'label' => 'c.png', 'reason' => 'Check it.']], $data['uncertain']);
		self::assertSame([3], array_column($data['not_attempted'], 'index'));
		self::assertStringNotContainsString("\u{202E}", $data['not_attempted'][0]['label']);
		self::assertSame('The time ran out.', $data['stopped']);
		self::assertSame('The time ran out.', $data['not_attempted'][0]['reason']);
		$receipt->conceal([0]);
		self::assertSame([[['index' => 0]], 'b.png'], [$receipt->toArray()['applied'], $receipt->toArray()['failed'][0]['label']]);
		$receipt->conceal(null);
		self::assertSame([['index' => 1]], $receipt->toArray()['failed']);
		self::assertSame($data['batch'], $receipt->toArray()['batch'], 'the counts stay');
		self::assertSame('Report', $data['title']);
	}

	/** @return void a complete batch says so and gives no recovery advice */
	public function testACompleteBatchHasNoAdvice(): void {
		$receipt = new BatchReceipt(['a', 'b']);
		$receipt->applied(0);
		$receipt->applied(1);
		$data = $receipt->toArray();
		self::assertSame('2 of 2 done and verified.', $data['message']);
		self::assertArrayNotHasKey('stopped', $data);
	}

	/** @return void a second outcome of the same item is a programming error */
	public function testASecondOutcomeIsRefused(): void {
		$receipt = new BatchReceipt(['a']);
		$receipt->failed(0, 'No.');
		$this->expectException(\LogicException::class);
		$receipt->applied(0);
	}

	/** @return void the window ends ten seconds early, and a shorter PHP limit shortens it */
	public function testTheClockKeepsAReserve(): void {
		$now = 100.0;
		$clock = new BatchClock(static function () use (&$now): float { return $now; }, 0);
		$end = $clock->start();
		self::assertSame(150.0, $end);
		$now = 140.0;
		self::assertTrue($clock->allowsAnother($end));
		$now = 140.1;
		self::assertFalse($clock->allowsAnother($end));
		$now = 0.0;
		self::assertSame(30.0, (new BatchClock(static fn (): float => 0.0, 30))->start());
	}

	/** @return void plan items keep their zero-based index and read from 1 */
	public function testPlanItemsAreNumbered(): void {
		$plan = BatchPlan::fields([['name' => 'a'], ['name' => 'b']]);
		self::assertSame(['count' => 2, 'items' => [['index' => 0, 'name' => 'a'], ['index' => 1, 'name' => 'b']]], $plan);
		self::assertSame(['- 1: a', '- 2: b'], BatchPlan::lines($plan, static fn (array $item): string => $item['name']));
		self::assertSame('Item 3 (files[2]): Taken. Nothing was changed.', BatchMessages::refused('files', 2, 'Taken.'));
	}

	/** @return void the receipt card names what is not done, inert, and other receipts gain no row */
	public function testTheReceiptCardNamesWhatIsNotDone(): void {
		$module = new class implements ToolModule {
			public function definitions(): array { return []; }
			public function call(string $name, array $arguments, string $userId): array { return []; }
		};
		$receipt = new BatchReceipt(['a.png', '**b**.png', 'c.png']);
		$receipt->applied(0);
		$receipt->failed(1, 'The name is taken.');
		$receipt->stop('The time ran out.');
		$result = WriteCardResult::receipt(ToolResult::json($receipt->toArray()), 'collectives_attach_files', true, $module);
		$rows = $result['structuredContent'][PlanCard::KEY]['rows'];
		self::assertSame([
			['kind' => 'warning', 'label' => 'Incomplete', 'text' => PlanText::inline($receipt->toArray()['message'], PlanCard::MAX_CELL_BYTES)],
			['kind' => 'warning', 'label' => 'Stopped', 'text' => 'The time ran out.'],
			['kind' => 'warning', 'label' => 'Failed', 'text' => '2: \*\*b\*\*.png — The name is taken.'],
			['kind' => 'warning', 'label' => 'Not attempted', 'text' => '3: c.png'],
		], array_values(array_filter($rows, static fn (array $row): bool => $row['kind'] === 'warning')));
		self::assertTrue($result['structuredContent'][PlanCard::KEY]['incomplete']);
		self::assertCount(count($rows), array_filter($rows, static fn (array $row): bool => $row['kind'] === 'warning'), 'the outcome is said once');
		$receipt->conceal(null);
		$rows = WriteCardResult::receipt(ToolResult::json($receipt->toArray()), 'collectives_attach_files', true, $module)['structuredContent'][PlanCard::KEY]['rows'];
		self::assertSame(['2', '3'], array_slice(array_column($rows, 'text'), 2), 'a concealed item has only its position');
		$done = new BatchReceipt(['a.png']);
		$done->applied(0);
		$card = WriteCardResult::receipt(ToolResult::json($done->toArray()), 'collectives_attach_files', true, $module)['structuredContent'][PlanCard::KEY];
		self::assertArrayNotHasKey('incomplete', $card);
		self::assertSame(['1 of 1 done and verified.'], array_column($card['rows'], 'text'));
		$plain = WriteCardResult::receipt(ToolResult::json(['message' => 'Done.', 'failed' => [['index' => 0]], 'stopped' => 'x']), 'talk_send_batch', true, $module);
		self::assertCount(1, $plain['structuredContent'][PlanCard::KEY]['rows']);
	}
}
