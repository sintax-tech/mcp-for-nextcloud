<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Mcp\Protocol;

use OCA\Mcp\Mcp\Protocol\ServerIdentity;
use OCA\Mcp\Tests\Unit\InstalledApp;
use OCP\App\IAppManager;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

/**
 * Server identity metadata announced to MCP clients (MCP 2025-11-25 Implementation.icons / SEP-973).
 */
final class ServerIdentityTest extends TestCase {
	/** A version distinct from appinfo/info.xml so a hardcoded version cannot pass. */
	private const SENTINEL = '9.9.9-sentinel';

	/**
	 * Builds absolute icon URLs exclusively through IURLGenerator, ignoring HTTP request headers,
	 * placing the light-background variant first (`app-dark.svg` = `#000` stroke -> `theme: light`,
	 * `app.svg` = `#fff` stroke -> `theme: dark`).
	 */
	public function testReturnsNameVersionAndIconsFromUrlGeneratorWithoutReadingRequestHeaders(): void {
		$apps = $this->createMock(IAppManager::class);
		InstalledApp::mock($apps, self::SENTINEL, $this->atLeastOnce());

		$urls = $this->createMock(IURLGenerator::class);
		$urls->expects($this->exactly(2))
			->method('imagePath')
			->willReturnCallback(static fn (string $app, string $image): string => "/sub/apps/$app/img/$image");
		$urls->expects($this->exactly(2))
			->method('getAbsoluteURL')
			->willReturnCallback(static fn (string $url): string => 'https://nextcloud.example.com' . $url);

		$previousHost = $_SERVER['HTTP_HOST'] ?? null;
		$previousForwarded = $_SERVER['HTTP_X_FORWARDED_HOST'] ?? null;
		$_SERVER['HTTP_HOST'] = 'evil.example.invalid';
		$_SERVER['HTTP_X_FORWARDED_HOST'] = 'forwarded.example.invalid';

		try {
			$identity = new ServerIdentity($apps, $urls);
			$info = $identity->serverInfo();
		} finally {
			if ($previousHost === null) {
				unset($_SERVER['HTTP_HOST']);
			} else {
				$_SERVER['HTTP_HOST'] = $previousHost;
			}
			if ($previousForwarded === null) {
				unset($_SERVER['HTTP_X_FORWARDED_HOST']);
			} else {
				$_SERVER['HTTP_X_FORWARDED_HOST'] = $previousForwarded;
			}
		}

		$this->assertSame([
			'name' => 'mcp-for-cloud',
			'version' => self::SENTINEL,
			'icons' => [
				[
					'src' => 'https://nextcloud.example.com/sub/apps/mcp/img/app-dark.svg',
					'mimeType' => 'image/svg+xml',
					'theme' => 'light',
				],
				[
					'src' => 'https://nextcloud.example.com/sub/apps/mcp/img/app.svg',
					'mimeType' => 'image/svg+xml',
					'theme' => 'dark',
				],
			],
		], $info);
	}

	/**
	 * Pins each SVG asset's real stroke colour to its opposite MCP background theme so swapping
	 * file names or themes fails immediately.
	 */
	public function testPinsEachSvgStrokeColourToItsOppositeMcpBackgroundTheme(): void {
		$imgDir = dirname(__DIR__, 4) . '/img';
		$apps = $this->createMock(IAppManager::class);
		InstalledApp::mock($apps, self::SENTINEL);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('imagePath')->willReturnCallback(static fn (string $app, string $image): string => "/apps/$app/img/$image");
		$urls->method('getAbsoluteURL')->willReturnCallback(static fn (string $url): string => 'https://cloud.example' . $url);

		$icons = (new ServerIdentity($apps, $urls))->serverInfo()['icons'];
		$this->assertCount(2, $icons);

		$expected = [
			['file' => 'app-dark.svg', 'colour' => '#000', 'theme' => 'light'],
			['file' => 'app.svg', 'colour' => '#fff', 'theme' => 'dark'],
		];
		foreach ($expected as $index => $spec) {
			$svg = (string) file_get_contents($imgDir . '/' . $spec['file']);
			$this->assertStringContainsString($spec['colour'], $svg, $spec['file']);
			$this->assertSame('https://cloud.example/apps/mcp/img/' . $spec['file'], $icons[$index]['src']);
			$this->assertSame($spec['theme'], $icons[$index]['theme']);
		}
	}

	/**
	 * The light-background icon variant (`app-dark.svg`) is omitted when that asset is absent on disk.
	 */
	public function testOmitsLightThemeIconWhenDarkStrokeAssetIsAbsent(): void {
		$dir = sys_get_temp_dir() . '/mcp-server-identity-' . bin2hex(random_bytes(6));
		mkdir($dir . '/img', 0775, true);
		file_put_contents($dir . '/img/app.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');

		try {
			$apps = $this->createMock(IAppManager::class);
			$apps->method('getAppVersion')->willReturn(self::SENTINEL);
			$apps->method('getAppPath')->willReturn($dir);

			$urls = $this->createMock(IURLGenerator::class);
			$urls->expects($this->once())
				->method('imagePath')
				->with('mcp', 'app.svg')
				->willReturn('/apps/mcp/img/app.svg');
			$urls->expects($this->once())
				->method('getAbsoluteURL')
				->with('/apps/mcp/img/app.svg')
				->willReturn('https://nextcloud.example.com/apps/mcp/img/app.svg');

			$identity = new ServerIdentity($apps, $urls);
			$this->assertSame([
				'name' => 'mcp-for-cloud',
				'version' => self::SENTINEL,
				'icons' => [
					[
						'src' => 'https://nextcloud.example.com/apps/mcp/img/app.svg',
						'mimeType' => 'image/svg+xml',
						'theme' => 'dark',
					],
				],
			], $identity->serverInfo());
		} finally {
			@unlink($dir . '/img/app.svg');
			@rmdir($dir . '/img');
			@rmdir($dir);
		}
	}

	/**
	 * Omits `icons` completely when no packaged SVG assets exist on disk.
	 */
	public function testOmitsIconsWhenNoAssetsExist(): void {
		$dir = sys_get_temp_dir() . '/mcp-server-identity-empty-' . bin2hex(random_bytes(6));
		mkdir($dir . '/img', 0775, true);

		try {
			$apps = $this->createMock(IAppManager::class);
			$apps->method('getAppVersion')->willReturn(self::SENTINEL);
			$apps->method('getAppPath')->willReturn($dir);
			$urls = $this->createMock(IURLGenerator::class);
			$urls->expects($this->never())->method('imagePath');

			$identity = new ServerIdentity($apps, $urls);
			$this->assertSame([
				'name' => 'mcp-for-cloud',
				'version' => self::SENTINEL,
			], $identity->serverInfo());
		} finally {
			@rmdir($dir . '/img');
			@rmdir($dir);
		}
	}
}
