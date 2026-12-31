<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Mcp\Activity;

use OCA\Mcp\Mcp\Activity\WriteOutcome;
use OCA\Mcp\Mcp\Activity\WriteOutcomeReader;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;

/** Asks the Activity reader about what a real write answered, whether it came back as a receipt or as a failure. */
trait ReadsWriteOutcome {
	/**
	 * @param callable(): array<string, mixed> $write confirmed call whose effect may exist without being whole
	 * @return array<string, mixed>|\Throwable the receipt or the failure, already checked to be read as incomplete
	 */
	private static function incompleteAnswer(callable $write): array|\Throwable {
		$reader = new WriteOutcomeReader();
		try {
			$answer = $write();
		} catch (\PHPUnit\Framework\Exception $failure) {
			throw $failure;
		} catch (\Throwable $failure) {
			self::assertSame(WriteOutcome::Incomplete, $reader->failure($failure), $failure::class . ': ' . $failure->getMessage());
			return $failure;
		}
		$result = isset($answer['content']) ? $answer : ToolResult::json($answer);
		self::assertSame(WriteOutcome::Incomplete, $reader->result($result), (string)json_encode($answer));
		return $answer;
	}
}
