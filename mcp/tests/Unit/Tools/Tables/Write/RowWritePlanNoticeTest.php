<?php

/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Tables\Write;

use OCA\Mcp\Mcp\Confirmation\PlanCard;
use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Confirmation\PlanRenderer;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\RendersPlans;
use OCA\Mcp\Modules\Tables\Editing\UpdateRowHandler;
use OCA\Mcp\Modules\Tables\Presentation\RowWritePlanRenderer;
use OCA\Mcp\Mcp\Tools\ToolModule;
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\TablesHandlers;
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\TablesScene;
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\TablesWriteWiring;
use OCA\Mcp\Tests\Unit\Tools\Tables\Support\WriteScene;
use PHPUnit\Framework\TestCase;

/**
 * A column numberMax that moves between the plan and the confirmation is named in the warning text.
 */
final class RowWritePlanNoticeTest extends TestCase {
	/**
	 * The rendered answer is not the approved plan: it carries a warning that cites numberMax.
	 *
	 * @return void
	 */
	public function testAChangedColumnLimitIsNamedInTheWarning(): void {
		$app = WriteScene::app();
		$arguments = ['table_id' => 1, 'row_id' => 5, 'cells' => [['column_id' => 12, 'value' => 20]]];
		$flow = TablesWriteWiring::flow($this, $app, 'alice');
		$plan = $flow->preview(UpdateRowHandler::TOOL, $arguments, 'alice', true);
		$before = self::text($plan);
		self::assertStringNotContainsString('### ', $before);
		$app->withColumn(['id' => 12, 'tableId' => 1, 'title' => 'Amount', 'type' => 'number', 'subtype' => '', 'numberMin' => 0, 'numberMax' => 2000]);
		try {
			$flow->handle(UpdateRowHandler::TOOL, $arguments + ['confirm' => true, PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]], 'alice', true);
			$this->fail('the old column limit was confirmed');
		} catch (PlanChanged $changed) {
			$message = $changed->plan['warnings'][0]['message'];
			$this->assertNotSame('', $message);
			$this->assertStringContainsString('numberMax', $message);
			$this->assertStringContainsString('12=2000', $message);
			$text = self::text($changed->plan);
			$this->assertStringContainsString('### ', $text);
			$this->assertStringContainsString('Warnings', $text);
			$this->assertStringContainsString('numberMax', $text);
			$this->assertStringContainsString('2000', $text);
			$this->assertNotSame($before, $text);
			$this->assertSame([], $app->callsOf('RowService', 'updateSet'));
		}
	}

	/** @return void a column name the card cuts asks for the answer in the chat, which has it whole */
	public function testALongColumnNameGoesToTheChat(): void {
		$module = TablesHandlers::module($this, TablesScene::app());
		foreach ([[200, false], [201, true]] as [$length, $chat]) {
			$title = str_repeat('n', $length - 3) . 'END';
			$app = WriteScene::app()->withColumn(['id' => 12, 'tableId' => 1, 'title' => $title, 'type' => 'number', 'subtype' => '']);
			$plan = TablesWriteWiring::flow($this, $app, 'alice')->preview(UpdateRowHandler::TOOL,
				['table_id' => 1, 'row_id' => 5, 'cells' => [['column_id' => 12, 'value' => 20]]], 'alice', true);
			$result = PlanRenderer::result($module, UpdateRowHandler::TOOL, $plan, true, false);
			$this->assertSame($chat, $result['structuredContent'][PlanCard::KEY]['replyInChat'] ?? false, (string)$length);
			$this->assertStringContainsString("**$title**", $result['content'][0]['text']);
		}
	}

	/** @return void the chat has the stored and the new value exactly; a card that cuts or flattens one asks for the answer in the chat */
	public function testAValueIsExactInTheChatAndACutOneLeavesTheCard(): void {
		$module = TablesHandlers::module($this, TablesScene::app());
		$long = str_repeat('0123456789', 130) . 'END-OF-TEXT';
		foreach ([['short *text*', false], [str_repeat('x', 1000), false], [str_repeat('á', 650), true], [$long, true], ["line  1\nline\t2", true]] as [$value, $chat]) {
			foreach ([[$value, 'new'], ['old', $value]] as [$before, $after]) {
				$app = WriteScene::app()->withRow(1, 5, [11 => 'Alpha', 14 => 'ok', 22 => $before]);
				$plan = TablesWriteWiring::flow($this, $app, 'alice')->preview(UpdateRowHandler::TOOL,
					['table_id' => 1, 'row_id' => 5, 'cells' => [['column_id' => 22, 'value' => $after]]], 'alice', true);
				$result = PlanRenderer::result($module, UpdateRowHandler::TOOL, $plan, true, false);
				$this->assertSame(1, preg_match('/^- \*\*Notes\*\*: (.*) → (.*)$/mu', $result['content'][0]['text'], $match));
				$shown = array_map(static fn (string $text): string => (string)preg_replace('/\\\\([^\w\s])/u', '$1', $text), [$match[1], $match[2]]);
				$exact = array_map(static fn (string $text): string => str_starts_with($text, '"') ? json_decode($text, flags: JSON_THROW_ON_ERROR) : $text, $shown);
				$this->assertSame([$before, $after], $exact);
				$card = $result['structuredContent'][PlanCard::KEY];
				$this->assertSame($chat, $card['replyInChat'] ?? false, mb_substr($value, 0, 20));
				$this->assertStringNotContainsString('END-OF-TEXT', (string)json_encode($card));
			}
		}
	}

	/** @return void a stored value too long to be read whole is said to be incomplete in the chat, with its size, and leaves the card */
	public function testAStoredValueReadInPartSaysSo(): void {
		$module = TablesHandlers::module($this, TablesScene::app());
		foreach ([[20000, false], [20004, true]] as [$length, $cut]) {
			$app = WriteScene::app()->withRow(1, 5, [11 => 'Alpha', 14 => 'ok', 22 => str_repeat('x', $length)]);
			$plan = TablesWriteWiring::flow($this, $app, 'alice')->preview(UpdateRowHandler::TOOL,
				['table_id' => 1, 'row_id' => 5, 'cells' => [['column_id' => 22, 'value' => 'new']]], 'alice', true);
			$this->assertSame($cut ? ['truncated' => true, 'totalChars' => 20004] : null, $plan['cells'][0]['beforeCut'] ?? null);
			$result = PlanRenderer::result($module, UpdateRowHandler::TOOL, $plan, true, false);
			$this->assertSame($cut, str_contains($result['content'][0]['text'], 'x… (incomplete: the whole value has 20004 characters) → new'), (string)$length);
			$card = $result['structuredContent'][PlanCard::KEY];
			$this->assertTrue($card['replyInChat'] ?? false);
		}
	}

	/**
	 * A numberMax of 2e-9 is not printed as 0, and the same text keeps more than eight decimal places.
	 *
	 * @return void
	 */
	public function testATinyOrLongNumberMaxStaysDistinct(): void {
		$tiny = $this->changedLimit(1e-9, 2e-9, 0);
		$this->assertMatchesRegularExpression('/12=(?:2(?:\.0)?[eE]-0?9|0\.000000002)/', $tiny['warnings'][0]['message']);
		$this->assertMatchesRegularExpression('/12=(?:2(?:\.0)?[eE]-0?9|0\.000000002)/', $tiny['text']);
		$long = 1.2345678912345;
		$rounded = rtrim(rtrim(sprintf('%.8F', $long), '0'), '.');
		$precise = $this->changedLimit(1.0, $long, 0);
		$this->assertNotSame($rounded, json_encode($long));
		$this->assertStringContainsString('12=' . json_encode($long), $precise['warnings'][0]['message']);
		$this->assertStringContainsString('12=' . json_encode($long), $precise['text']);
		$this->assertStringNotContainsString('12=' . $rounded . ',', $precise['warnings'][0]['message'] . ',');
	}

	/**
	 * The last numeric column stays visible when the single warning is longer than the envelope cut.
	 *
	 * @return void
	 */
	public function testTheLastChangedNumberMaxStaysVisible(): void {
		$app = WriteScene::app();
		for ($id = 40; $id <= 90; $id++) {
			$app->withColumn(['id' => $id, 'tableId' => 1, 'title' => 'Number ' . $id, 'type' => 'number', 'subtype' => '', 'numberMax' => 1000]);
		}
		$arguments = ['table_id' => 1, 'row_id' => 5, 'cells' => [['column_id' => 12, 'value' => 20]]];
		$flow = TablesWriteWiring::flow($this, $app, 'alice');
		$plan = $flow->preview(UpdateRowHandler::TOOL, $arguments, 'alice', true);
		$app->withColumn(['id' => 90, 'tableId' => 1, 'title' => 'Number 90', 'type' => 'number', 'subtype' => '', 'numberMax' => 2000]);
		try {
			$flow->handle(UpdateRowHandler::TOOL, $arguments + ['confirm' => true, PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]], 'alice', true);
			$this->fail('the old column limit was confirmed');
		} catch (PlanChanged $changed) {
			$this->assertStringContainsString('90=2000', $changed->plan['warnings'][0]['message']);
			$this->assertStringContainsString('90=2000', self::text($changed->plan));
			$this->assertStringContainsString('90=2000', (new RowWritePlanRenderer())->render($changed->plan) ?? '');
			$this->assertSame([], $app->callsOf('RowService', 'updateSet'));
		}
	}

	/**
	 * Confirms a row write after numberMax of column 12 moves.
	 *
	 * @param float $from the limit the approved plan bound
	 * @param float $to the limit found at confirmation
	 * @param int|float $value the cell value
	 * @return array{warnings: array<int, array<string, mixed>>, text: string} the new plan's warning and rendered answer
	 */
	private function changedLimit(float $from, float $to, int|float $value): array {
		$app = WriteScene::app();
		$column = ['id' => 12, 'tableId' => 1, 'title' => 'Amount', 'type' => 'number', 'subtype' => '', 'numberMin' => 0, 'numberMax' => $from];
		$app->withColumn($column);
		$arguments = ['table_id' => 1, 'row_id' => 5, 'cells' => [['column_id' => 12, 'value' => $value]]];
		$flow = TablesWriteWiring::flow($this, $app, 'alice');
		$plan = $flow->preview(UpdateRowHandler::TOOL, $arguments, 'alice', true);
		$column['numberMax'] = $to;
		$app->withColumn($column);
		try {
			$flow->handle(UpdateRowHandler::TOOL, $arguments + ['confirm' => true, PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]], 'alice', true);
			$this->fail('the old column limit was confirmed');
		} catch (PlanChanged $changed) {
			$this->assertSame([], $app->callsOf('RowService', 'updateSet'));
			return ['warnings' => $changed->plan['warnings'], 'text' => self::text($changed->plan)];
		}
	}

	/**
	 * The person's Markdown, body from the row renderer and warnings from the common envelope.
	 *
	 * @param array<string, mixed> $plan the plan
	 * @return string the rendered answer
	 */
	private static function text(array $plan): string {
		return PlanRenderer::render(new class implements ToolModule, RendersPlans {
			/**
			 * No tool definition. This stand-in only renders.
			 *
			 * @return list<array<string, mixed>>
			 */
			public function definitions(): array {
				return [];
			}

			/**
			 * Unused. The test never calls a tool through this module.
			 *
			 * @param string $name Tool name.
			 * @param array<string, mixed> $arguments Call arguments.
			 * @param string $userId Actor.
			 * @return array{content: list<array{type: string, text: string}>} Empty content.
			 */
			public function call(string $name, array $arguments, string $userId): array {
				return ['content' => []];
			}

			/**
			 * The row-write body, including one line per numeric limit.
			 *
			 * @param string $tool Tool name.
			 * @param array<string, mixed> $plan Structured plan.
			 * @return string|null Readable body.
			 */
			public function renderPlan(string $tool, array $plan): ?string {
				return (new RowWritePlanRenderer())->render($plan);
			}
		}, UpdateRowHandler::TOOL, $plan);
	}
}
