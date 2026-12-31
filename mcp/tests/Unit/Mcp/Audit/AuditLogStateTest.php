<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Mcp\Audit;

use OCA\Mcp\Mcp\Audit\AuditLogState;
use OCP\App\IAppManager;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The panel says what is missing for the native Auditing app to keep a line, and never promises what a custom rule decides. */
final class AuditLogStateTest extends TestCase {
	/** @param array<string, mixed> $system values of the server configuration */
	#[DataProvider('installations')]
	public function testTheStateFollowsTheAppAndTheLogLevel(bool $enabled, array $system, AuditLogState $expected): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForAnyone')->with('admin_audit')->willReturn($enabled);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturnCallback(static fn (string $key, mixed $default = ''): mixed => $system[$key] ?? $default);
		self::assertSame($expected, AuditLogState::of($apps, $config));
	}

	/** @return iterable<string, array{bool, array<string, mixed>, AuditLogState}> */
	public static function installations(): iterable {
		$app = ['admin_audit'];
		yield 'new installation' => [false, [], AuditLogState::AppDisabled];
		yield 'app disabled at a low level' => [false, ['loglevel' => 0], AuditLogState::AppDisabled];
		yield 'default level' => [true, [], AuditLogState::LevelDiscards];
		yield 'warning' => [true, ['loglevel' => 2], AuditLogState::LevelDiscards];
		yield 'invalid level' => [true, ['loglevel' => 'info'], AuditLogState::LevelDiscards];
		yield 'info' => [true, ['loglevel' => 1], AuditLogState::Ready];
		yield 'debug as text' => [true, ['loglevel' => '0'], AuditLogState::Ready];
		yield 'info as text, at the limit' => [true, ['loglevel' => '1', 'log.condition' => []], AuditLogState::Ready];
		// Any rule may keep or drop a line that the plain level does not: neither answer is safe.
		foreach ([0, 2] as $level) {
			yield "rule for the app at level $level" => [true, ['loglevel' => $level, 'log.condition' => ['apps' => $app]], AuditLogState::Conditional];
			yield "rule for another app at level $level" => [true, ['loglevel' => $level, 'log.condition' => ['apps' => ['files']]], AuditLogState::Conditional];
			yield "rule by text at level $level" => [true, ['loglevel' => $level, 'log.condition' => ['matches' => [['message' => 'MCP write', 'loglevel' => 2]]]], AuditLogState::Conditional];
			yield "rule by account at level $level" => [true, ['loglevel' => $level, 'log.condition' => ['users' => ['alice']]], AuditLogState::Conditional];
			yield "rule by secret at level $level" => [true, ['loglevel' => $level, 'log.condition' => ['shared_secret' => 'x']], AuditLogState::Conditional];
			yield "rule that sets the level of the app at level $level" => [true, ['loglevel' => $level, 'log.condition' => ['matches' => [['apps' => $app, 'loglevel' => 3]]]], AuditLogState::Conditional];
			yield "unknown shape at level $level" => [true, ['loglevel' => $level, 'log.condition' => 'admin_audit'], AuditLogState::Conditional];
		}
		yield 'rule with the app disabled' => [false, ['log.condition' => ['apps' => $app]], AuditLogState::AppDisabled];
	}
}
