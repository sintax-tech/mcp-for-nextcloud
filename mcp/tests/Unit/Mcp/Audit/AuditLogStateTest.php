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

/** The panel says what is missing for the native Auditing app to keep a line, by the rules of the server's logger. */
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
		yield 'condition for the app' => [true, ['log.condition' => ['apps' => $app]], AuditLogState::Ready];
		yield 'condition for another app' => [true, ['log.condition' => ['apps' => ['files']]], AuditLogState::LevelDiscards];
		yield 'match for the app' => [true, ['log.condition' => ['matches' => [['apps' => $app]]]], AuditLogState::Ready];
		yield 'match that raises the level' => [true, ['loglevel' => 0, 'log.condition' => ['matches' => [['apps' => $app, 'loglevel' => 2]]]], AuditLogState::LevelDiscards];
		yield 'match for one account only' => [true, ['log.condition' => ['matches' => [['apps' => $app, 'users' => ['alice']]]]], AuditLogState::LevelDiscards];
		yield 'broken condition' => [true, ['log.condition' => 'admin_audit'], AuditLogState::LevelDiscards];
	}
}
