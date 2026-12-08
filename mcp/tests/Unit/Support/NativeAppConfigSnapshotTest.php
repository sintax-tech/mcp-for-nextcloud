<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Support;

use OCA\Mcp\Tests\Integration\Support\NativeAppConfigSnapshot;
use OCP\{IAppConfig, IConfig};
use PHPUnit\Framework\TestCase;

/** The fixture must restore native types and flags, including deletion, without exposing settings on mismatch. */
final class NativeAppConfigSnapshotTest extends TestCase {
	/** @return void Typed setters and the legacy mixed setter keep their distinct contracts. */
	public function testRestoresAllNativeTypesFlagsAndAbsence(): void {
		$types = ['Mixed' => [IAppConfig::VALUE_MIXED, 'legacy'], 'String' => [IAppConfig::VALUE_STRING, 'typed'],
			'Int' => [IAppConfig::VALUE_INT, 17], 'Float' => [IAppConfig::VALUE_FLOAT, 2.5],
			'Bool' => [IAppConfig::VALUE_BOOL, true], 'Array' => [IAppConfig::VALUE_ARRAY, ['owned' => 'value']]];
		$rows = [];
		foreach ($types as $name => [$type, $value]) {
			$rows[$name] = ['type' => $type, 'value' => $value, 'lazy' => true, 'sensitive' => true];
		}
		$original = $rows;
		$config = $this->createMock(IAppConfig::class);
		$legacy = $this->createMock(IConfig::class);
		// The native getters observe current state, not the original captured snapshot.
		$config->method('getKeys')->willReturnCallback(static function () use (&$rows): array { return array_keys($rows); });
		$config->method('getDetails')->willReturnCallback(static function (string $app, string $key) use (&$rows): array { return $rows[$key]; });
		$config->method('hasKey')->willReturnCallback(static function (string $app, string $key) use (&$rows): bool { return isset($rows[$key]); });
		$config->method('getValueType')->willReturnCallback(static function (string $app, string $key) use (&$rows): int { return $rows[$key]['type']; });
		$config->method('deleteKey')->willReturnCallback(static function (string $app, string $key) use (&$rows): void { unset($rows[$key]); });
		foreach ($types as $name => [$type]) {
			if ($name === 'Mixed') { continue; }
			$config->method('getValue' . $name)->willReturnCallback(static function (string $app, string $key) use (&$rows): mixed { return $rows[$key]['value']; });
			$config->method('setValue' . $name)->willReturnCallback(static function (string $app, string $key, mixed $value, bool $lazy, bool $sensitive = false) use (&$rows, $type): bool {
				if (isset($rows[$key]) && $rows[$key]['type'] !== $type) { throw new \LogicException('Native type conflict'); }
				$rows[$key] = compact('type', 'value', 'lazy', 'sensitive'); return true;
			});
		}
		$legacy->expects(self::once())->method('setAppValue')->willReturnCallback(static function (string $app, string $key, string $value) use (&$rows): void {
			$rows[$key] = ['type' => IAppConfig::VALUE_MIXED, 'value' => $value, 'lazy' => false, 'sensitive' => false];
		});
		foreach (['Sensitive' => 'sensitive', 'Lazy' => 'lazy'] as $method => $flag) {
			$config->method('update' . $method)->willReturnCallback(static function (string $app, string $key, bool $value) use (&$rows, $flag): bool { $rows[$key][$flag] = $value; return true; });
		}
		$snapshot = new NativeAppConfigSnapshot($config, $legacy, 'mcp');
		$rows['String'] = ['type' => IAppConfig::VALUE_INT, 'value' => 9, 'lazy' => false, 'sensitive' => false];
		unset($rows['Array']);
		$rows['created'] = ['type' => IAppConfig::VALUE_STRING, 'value' => 'scene', 'lazy' => false, 'sensitive' => false];
		$snapshot->restore();
		ksort($original); ksort($rows);
		self::assertSame(hash('sha256', serialize($original)), hash('sha256', serialize($rows)), 'Native metadata and absence must match');
	}
}
