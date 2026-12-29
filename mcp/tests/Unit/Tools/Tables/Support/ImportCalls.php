<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Tables\Support;

use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, UncertainWriteFailure};

/** How the tests of tables_import_file plan, confirm and read an answer. The test has the constants FILE and ARGUMENTS and the property $app. */
trait ImportCalls {
	/** @param string $content bytes @param string $path file @return ImportRig the tool for alice, with that file */
	private function rig(string $content, string $path = self::FILE): ImportRig {
		$rig = ImportRig::of($this, $this->app);
		$rig->files = [$path => $content];
		return $rig;
	}

	/** @param array<string, mixed> $plan approved plan @param string $path file @return array<string, mixed> its confirmation */
	private static function confirmed(array $plan, string $path = self::FILE): array {
		return ['path' => $path, 'confirm' => true, 'plan_state' => $plan['plan_state']] + self::ARGUMENTS;
	}

	/** @return list<array<int, mixed>> values of the rows that were not in the scene */
	private function added(): array {
		return array_map(fn (int $id): array => $this->app->row(1, $id)['data'], array_values(array_diff($this->app->rowIds(1), [5, 6])));
	}

	/** @param callable(): mixed $call confirmed call @param string $why what changed @return array<string, mixed> the new plan */
	private function assertChanged(callable $call, string $why): array {
		try {
			$call();
		} catch (PlanChanged $changed) {
			return $changed->plan;
		}
		$this->fail($why);
	}

	/** @param callable(): mixed $call call to refuse @return string its message */
	private function refusal(callable $call): string {
		try {
			$call();
		} catch (ToolFailure|\InvalidArgumentException $refusal) {
			$this->assertNotInstanceOf(UncertainWriteFailure::class, $refusal);
			return $refusal->getMessage();
		}
		$this->fail('the call was not refused');
	}

	/** @param array<string, mixed> $answer MCP answer @return array<string, mixed> its text, decoded */
	private static function json(array $answer): array {
		return json_decode($answer['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
	}
}
