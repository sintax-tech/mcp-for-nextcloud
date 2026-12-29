<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Mcp\Activity;

use OCA\Mcp\AppInfo\Application;
use OCA\Mcp\Mcp\Activity\WriteOutcome;
use OCA\Mcp\Mcp\Activity\WriteOutcomeReader;
use OCA\Mcp\Mcp\Confirmation\WriteGate;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Tools\ToolTitles;
use PHPUnit\Framework\TestCase;

/**
 * Every write tool the modules define has its signals classified by hand in {@see WriteSignals}. A new write without
 * an entry fails here, and so does an entry whose signal is read as another outcome.
 */
final class CatalogOutcomeTest extends TestCase {
	private const LIB = __DIR__ . '/../../../../lib';

	public function testEveryWriteToolIsClassifiedAndNothingElseIs(): void {
		$tools = array_keys(self::writes());
		self::assertGreaterThan(100, count($tools));
		self::assertSame([], array_values(array_diff($tools, array_keys(WriteSignals::TOOLS))), 'writes without an entry in WriteSignals');
		self::assertSame([], array_values(array_diff(array_keys(WriteSignals::TOOLS), $tools)), 'entries of tools that no longer exist');
		foreach ($tools as $tool) {
			self::assertNotNull(ToolTitles::known($tool), $tool . ' has no title for its event');
		}
	}

	public function testEachSignalOfEachToolIsReadAsItsOutcome(): void {
		$reader = new WriteOutcomeReader();
		foreach (WriteSignals::TOOLS as $tool => $signals) {
			self::assertSame(WriteOutcome::Written, $reader->result(ToolResult::json(['id' => 1])), $tool);
			foreach ($signals as $signal) {
				[$outcome, $receipt] = WriteSignals::SIGNALS[$signal];
				self::assertSame($outcome, $reader->result(ToolResult::json($receipt + ['id' => 1])), $tool . ': ' . $signal);
			}
		}
		self::assertSame([], array_diff(array_keys(WriteSignals::SIGNALS), array_merge(...array_values(WriteSignals::TOOLS))), 'signals no tool emits');
	}

	/** The list describes the code: a signal is written somewhere in the module, or in what the modules share. */
	public function testTheListedSignalsExistInTheSourceOfTheModule(): void {
		$shared = self::source('/Platform') . self::source('/Mcp/Confirmation') . self::source('/Modules/Files');
		foreach (self::writes() as $tool => $module) {
			$source = $shared . self::source('/Modules/' . $module);
			foreach (WriteSignals::TOOLS[$tool] ?? [] as $signal) {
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
					$writes[] = [$module, $definition];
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
