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
use OCA\Mcp\Mcp\Tools\ToolTitles;
use PHPUnit\Framework\TestCase;

/**
 * Walks every write of the published catalog and reads the answer its recorded transcript holds for a confirmed call.
 * A new write tool without a recorded answer fails here, so nobody can add one whose outcome was never looked at.
 */
final class CatalogOutcomeTest extends TestCase {
	private const CONTRACT = __DIR__ . '/../../Contract';

	/** Tools whose answer is a one-time link: the file changes later, outside the call. */
	private const LINKS = ['files_checkout', 'files_upload'];

	/** Writes the recorded discovery leaves out because of an optional dependency. */
	private const OPTIONAL = ['routines_create_mail_card'];

	/** Native snapshots both status tools answer with; their transcripts record the calls and not the answer. */
	private const STATUS = ['status' => 'dnd', 'message' => 'At the desk', 'message_id' => null, 'removed_backup' => true];

	public function testEveryWriteOfTheCatalogHasAClassifiedAnswer(): void {
		$answers = self::answers();
		$reader = new WriteOutcomeReader();
		$writes = self::writes();
		self::assertGreaterThan(100, count($writes));
		foreach ($writes as $tool) {
			self::assertNotEmpty($answers[$tool] ?? [], $tool . ' has no recorded answer of a confirmed call');
			foreach ($answers[$tool] as $answer) {
				if (($answer['isError'] ?? false) === true) {
					self::assertSame(WriteOutcome::Nothing, $reader->result($answer), $tool . ' refused');
					continue;
				}
				self::assertSame(in_array($tool, self::LINKS, true) ? WriteOutcome::Nothing : WriteOutcome::Written,
					$reader->result($answer), $tool . ' confirmed');
			}
			self::assertNotSame([], array_filter($answers[$tool], static fn (array $answer): bool => ($answer['isError'] ?? false) !== true), $tool . ' has only refusals');
			self::assertNotNull(ToolTitles::known($tool), $tool . ' has no title for its event');
		}
	}

	/** @return list<string> names of every published write */
	private static function writes(): array {
		$golden = self::json(self::CONTRACT . '/golden/discovery.all-on.json');
		$tools = array_filter($golden['tools/list']['body']['result']['tools'],
			static fn (array $tool): bool => ($tool['annotations']['readOnlyHint'] ?? false) !== true);
		return [...array_values(array_column($tools, 'name')), ...self::OPTIONAL];
	}

	/** @return array<string, list<array<string, mixed>>> answers of confirmed calls by tool */
	private static function answers(): array {
		$answers = ['status_set_type' => [ToolResult::json(self::STATUS)], 'status_set_message' => [ToolResult::json(self::STATUS)]];
		foreach (glob(self::CONTRACT . '/effects/*.json') as $file) {
			$transcript = self::json($file);
			$tool = $transcript['tool'] ?? null;
			if (is_string($tool) && is_array($transcript['receipt'] ?? null)) {
				$answers[$tool][] = ToolResult::json($transcript['receipt']);
			}
			foreach ($transcript['steps'] ?? [] as $step) {
				$result = $step['response']['body']['result'] ?? null;
				if (is_string($tool) && ($step['step'] ?? null) === 'confirmed' && is_array($result)) {
					$answers[$tool][] = $result;
				}
			}
		}
		return $answers;
	}

	/** @return array<array-key, mixed> decoded file */
	private static function json(string $file): array {
		return json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
	}
}
