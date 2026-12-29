<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Modules\Tables\Integration\TablesWriteCapabilities;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;

/** Coverage for the native classes only the import names: they are proven in the releases the import opens with, and in no older one. */
final class ImportSurfaceContract {
	/**
	 * @param TestCase $test owner of the assertions and mocks
	 * @param string $class native class the fixture of the major does not have
	 * @param string $major Nextcloud major of the contract
	 * @return bool whether the import evidence covers the class
	 */
	public static function handles(TestCase $test, string $class, string $major): bool {
		$evidence = json_decode((string)file_get_contents(__DIR__ . '/../../../fixtures/nextcloud-api/tables/tables-import.json'), true, 512, JSON_THROW_ON_ERROR);
		foreach ($evidence as $release) {
			if (!isset($release['surfaces'][$class])) return false;
		}
		$mock = new \ReflectionMethod($test, 'createMock');
		foreach (['2.3.2' => false, '2.4.0' => true, '2.5.0' => true] as $version => $open) {
			$apps = $mock->invoke($test, IAppManager::class);
			$apps->method('getAppVersion')->willReturn($version);
			$apps->method('isEnabledForAnyone')->willReturn(true);
			$probe = new TablesWriteCapabilities($apps, new \Psr\Log\NullLogger(), (int)$major, static fn (): bool => true);
			$test::assertSame($open && isset($evidence[$version]) && in_array($major, ['34', '35'], true), $probe->supports(TablesWriteCapabilities::IMPORT), $version . ' ' . $major);
		}
		return true;
	}
}
