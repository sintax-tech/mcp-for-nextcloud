<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Mcp\Activity;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\AppInfo\Application;
use OCA\Mcp\Mcp\Activity\{ActivityTarget, WriteOutcome};
use OCA\Mcp\Mcp\Activity\WriteOutcomeReader;
use OCA\Mcp\Mcp\Confirmation\WriteGate;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Tools\ToolTitles;
use OCA\Mcp\Modules\Files\Creation\FileCreationFailure;
use PHPUnit\Framework\TestCase;

/**
 * Every write tool the modules define has its signals classified by hand in {@see WriteSignals}. A new write without
 * an entry fails here, and so does an entry whose signal is read as another outcome.
 *
 * The answers of incomplete-answers.json were recorded from the named tests, which run the real write of the tool with
 * its native service failing or no longer confirming the change. The message of a failure is not kept.
 */
final class CatalogOutcomeTest extends TestCase {
	private const LIB = __DIR__ . '/../../../../lib';

	/** Writes that never leave a change behind: they answer a one-time link, and the file changes when it is used. */
	private const ONLY_LINKS = ['files_checkout', 'files_upload'];


	public function testEveryWriteToolIsClassifiedAndNothingElseIs(): void {
		$tools = array_keys(self::writes());
		self::assertGreaterThan(100, count($tools));
		self::assertSame([], array_values(array_diff($tools, array_keys(WriteSignals::TOOLS))), 'writes without an entry in WriteSignals');
		self::assertSame([], array_values(array_diff(array_keys(WriteSignals::TOOLS), $tools)), 'entries of tools that no longer exist');
		foreach ($tools as $tool) {
			self::assertNotNull(ToolTitles::known($tool), $tool . ' has no title for its event');
		}
	}

	public function testEveryWriteDeclaresAnActivityTargetOrExplicitlyOmitsIt(): void {
		foreach (self::definitions() as [, $definition]) {
			$tool = $definition['name'];
			self::assertArrayHasKey('activityTarget', $definition, $tool);
			$rules = $definition['activityTarget'];
			if ($rules === false) continue;
			self::assertNotEmpty($rules, $tool);
			self::assertDoesNotMatchRegularExpression('/_(delete|remove|revoke)(_|$)/', $tool);
			foreach ($rules as $rule) {
				self::assertMatchesRegularExpression('/\A[a-zA-Z][a-zA-Z0-9_.]*\z/D', $rule['id'], $tool);
				self::assertNotNull(ActivityTarget::of($rule['kind'],
					$rule['kind'] === 'event' ? 'event-uid' : 5, $rule['kind'] === 'event' ? '/calendars/a/a' : null), $tool);
			}
		}
	}

	/** A catalog path is useful only when it resolves uniquely from the successful response of its own tool. */
	public function testActivityTargetsComeFromConfirmedEffects(): void {
		$definitions = [];
		foreach (self::definitions() as [, $definition]) {
			if (is_array($definition['activityTarget'] ?? false)) {
				$definitions[$definition['name']] = $definition;
			}
		}
		$reader = new WriteOutcomeReader();
		$witnessed = [];
		foreach (ActivityTargetReceipts::CASES as [$file, $step, $kind, $id, $calendar]) {
			$effect = json_decode((string)file_get_contents(__DIR__ . '/../../Contract/effects/' . $file), true, flags: JSON_THROW_ON_ERROR);
			$tool = $effect['tool'];
			self::assertArrayHasKey($tool, $definitions, $file);
			$answer = $step === null ? ToolResult::json($effect['receipt']) : array_column($effect['steps'], 'response', 'step')[$step]['body']['result'];
			// The effect recorder replaces dynamic integers with unquoted markers after recording.
			if (isset($answer['content'][0]['text'])) {
				$answer['content'][0]['text'] = preg_replace('/(:\s*)<[a-zA-Z][a-zA-Z0-9_-]*#[0-9]+>(?=\s*[,}\]])/', '$1null', $answer['content'][0]['text']);
			}
			self::assertSame(WriteOutcome::Written, $reader->result($answer), $file);
			$definition = $definitions[$tool];
			$expected = ActivityTarget::of($kind, $id, $calendar);
			self::assertNotNull($expected, $file);
			self::assertEquals($expected, ActivityTarget::fromAnswer($definition, $answer), $file);
			$receipt = WriteOutcomeReader::receipt($answer);
			foreach ($definition['activityTarget'] as $index => $rule) {
				if (ActivityTarget::select($rule, $receipt) !== null) {
					$witnessed[$tool][$index] = true;
				}
			}
		}
		foreach ($definitions as $tool => $definition) {
			self::assertCount(count($definition['activityTarget']), $witnessed[$tool] ?? [], $tool);
		}
	}

	public function testEachSignalOfEachToolIsReadAsItsOutcome(): void {
		$reader = new WriteOutcomeReader();
		foreach (WriteSignals::TOOLS as $tool => $signals) {
			self::assertSame(WriteOutcome::Written, $reader->result(ToolResult::json(['id' => 1])), $tool);
			foreach (self::receipts($signals) as $signal) {
				[$outcome, $receipt] = WriteSignals::SIGNALS[$signal];
				self::assertSame($outcome, $reader->result(ToolResult::json($receipt + ['id' => 1])), $tool . ': ' . $signal);
			}
		}
		self::assertSame([], array_diff([...array_keys(WriteSignals::SIGNALS), ...array_keys(WriteSignals::RAISED)], array_merge(...array_values(WriteSignals::TOOLS))), 'signals no tool emits');
	}

	/** What a tool really answers after a write that is not whole is read as such, and by a signal of its own list. */
	public function testARealIncompleteAnswerOfEachToolIsReadAsIncomplete(): void {
		$reader = new WriteOutcomeReader();
		$answers = json_decode((string)file_get_contents(__DIR__ . '/incomplete-answers.json'), true, flags: JSON_THROW_ON_ERROR);
		self::assertEqualsCanonicalizing(array_diff(array_keys(self::writes()), self::ONLY_LINKS), array_keys($answers));
		foreach ($answers as $tool => $answer) {
			[$class, $method] = explode('::', $answer['from']);
			self::assertTrue(method_exists($class, $method), $tool . ': ' . $answer['from']);
			$listed = WriteSignals::TOOLS[$tool];
			if (isset($answer['failure'])) {
				$failure = self::raised($answer);
				self::assertSame(WriteOutcome::Incomplete, $reader->failure($failure), $tool);
				$kinds = array_filter(WriteSignals::RAISED, static fn (string $kind): bool => $failure instanceof $kind);
				self::assertContains(array_key_first($kinds), $listed, $tool . ' does not list how it fails');
				continue;
			}
			$result = ['isError' => $answer['isError'] ?? false] + ToolResult::json($answer['receipt']);
			self::assertSame(WriteOutcome::Incomplete, $reader->result($result), $tool);
			$carried = array_filter(self::receipts($listed), static fn (string $signal): bool => WriteSignals::SIGNALS[$signal][0] === WriteOutcome::Incomplete
				&& self::carries($answer['receipt'], WriteSignals::SIGNALS[$signal][1]));
			self::assertNotSame([], $carried, $tool . ' does not list the signal of its receipt');
		}
	}

	public function testAToolThatOnlyAnswersALinkListsNoIncompleteAnswer(): void {
		foreach (self::ONLY_LINKS as $tool) {
			self::assertSame(['shared', 'link'], WriteSignals::TOOLS[$tool]);
		}
	}

	/** The list describes the code: a signal is written somewhere in the module, or in what the modules share. */
	public function testTheListedSignalsExistInTheSourceOfTheModule(): void {
		$shared = self::source('/Platform') . self::source('/Mcp/Confirmation') . self::source('/Modules/Files');
		foreach (self::writes() as $tool => $module) {
			$source = $shared . self::source('/Modules/' . $module);
			foreach (self::receipts(WriteSignals::TOOLS[$tool] ?? []) as $signal) {
				$receipt = WriteSignals::SIGNALS[$signal][1];
				array_walk_recursive($receipt, static function (mixed $value, int|string $key) use ($source, $tool, $signal): void {
					if (is_string($key) && !in_array($key, ['id', 'from'], true)) {
						self::assertStringContainsString("'" . $key . "'", $source, $tool . ': ' . $signal);
					}
					if (is_string($value) && in_array($key, ['status', 'outcome'], true)) {
						self::assertStringContainsString("'" . $value . "'", $source, $tool . ': ' . $signal);
					}
				});
			}
		}
	}

	/** A shared place asks once more: a schema with confirm_shared and an entry without that answer disagree. */
	public function testTheSharedConfirmationFollowsTheSchema(): void {
		foreach (self::definitions() as [$module, $definition]) {
			$schema = json_decode((string)json_encode($definition['inputSchema']), true);
			$signals = WriteSignals::TOOLS[$definition['name']] ?? [];
			// A routine turns the shared question of its steps into a refusal.
			$asks = in_array($module === 'Routines' ? 'refused' : 'shared', $signals, true);
			self::assertSame(isset($schema['properties']['confirm_shared']), $asks, $definition['name']);
		}
	}

	/**
	 * @param list<string> $signals names listed for a tool
	 * @return list<string> those a receipt carries, without the raised ones
	 */
	private static function receipts(array $signals): array {
		return array_values(array_diff($signals, array_keys(WriteSignals::RAISED)));
	}

	/**
	 * @param array{failure: class-string<\Throwable>, code: int, uncertain?: bool} $answer recorded failure
	 * @return \Throwable the same failure, without its message
	 */
	private static function raised(array $answer): \Throwable {
		$class = $answer['failure'];
		return match ($class) {
			PolicyUnavailable::class => new PolicyUnavailable(uncertain: $answer['uncertain'] ?? false),
			FileCreationFailure::class => new FileCreationFailure(''),
			default => new $class('', $answer['code']),
		};
	}

	/**
	 * @param array<array-key, mixed> $receipt recorded receipt, or a part of it
	 * @param array<array-key, mixed> $signal fragment of the list: counts and lists only say none or some
	 * @return bool whether the receipt has the fragment
	 */
	private static function carries(array $receipt, array $signal): bool {
		foreach ($signal as $key => $value) {
			$found = $receipt[$key] ?? null;
			$same = match (true) {
				is_int($value) => is_int($found) && ($found === 0) === ($value === 0),
				is_array($value) && array_is_list($value) => is_array($found) && $found !== [],
				is_array($value) => is_array($found) && self::carries($found, $value),
				default => $found === $value,
			};
			if (!$same) {
				return false;
			}
		}
		return true;
	}

	/** @return array<string, string> directory of the module by write tool */
	private static function writes(): array {
		$tools = [];
		foreach (self::definitions() as [$module, $definition]) {
			$tools[$definition['name']] = $module;
		}
		return $tools;
	}

	/** @return list<array{string, array<string, mixed>}> every write the modules define, optional ones included */
	private static function definitions(): array {
		$writes = [];
		foreach (Application::MODULES as $class) {
			$module = explode('\\', substr($class, strlen('OCA\\Mcp\\Modules\\')))[0];
			foreach ((new \ReflectionClass($class))->newInstanceWithoutConstructor()->definitions() as $definition) {
				if (WriteGate::isWrite($definition)) {
					$target = $class::activityTarget($definition['name']);
					$writes[] = [$module, $target === null ? $definition : $definition + ['activityTarget' => $target]];
				}
			}
		}
		return $writes;
	}

	/** @return string PHP source below a directory of lib */
	private static function source(string $directory): string {
		$source = '';
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::LIB . $directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
			$source .= $file->getExtension() === 'php' ? file_get_contents($file->getPathname()) : '';
		}
		return $source;
	}
}
