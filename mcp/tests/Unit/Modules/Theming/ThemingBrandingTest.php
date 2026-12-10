<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Theming;

use OCA\Mcp\Modules\Theming\Integration\ThemingBranding;
use OCP\Defaults;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Instance branding keeps logos optional and bounds reads from the native image service. */
final class ThemingBrandingTest extends TestCase {
	/** @return iterable<string, array{int|null, int, bool}> native size, actual bytes and whether to render the logo */
	public static function logos(): iterable {
		$max = ThemingBranding::MAX_LOGO_BYTES;
		yield 'absent' => [null, 0, false];
		yield 'at limit' => [$max, $max, true];
		yield 'oversized before opening' => [$max + 1, $max + 1, false];
		yield 'grew after size check' => [$max, $max + 1, false];
	}

	/** @param int|null $size native size @param int $bytes actual bytes @param bool $render whether a logo is expected */
	#[DataProvider('logos')]
	public function testReadsThemedNameAndAccentWithBoundedLogo(?int $size, int $bytes, bool $render): void {
		$defaults = $this->createMock(Defaults::class);
		$defaults->method('getTitle')->willReturn('  My cloud  ');
		$defaults->method('getColorPrimary')->willReturn('#000000');
		$defaults->method('getDefaultColorPrimary')->willReturn('#ffeb3b');
		$file = $this->createMock(ISimpleFile::class);
		$payload = str_repeat('p', $bytes);
		$file->method('getSize')->willReturn($size ?? 0);
		$file->expects($size !== null && $size <= ThemingBranding::MAX_LOGO_BYTES ? $this->once() : $this->never())
			->method('read')->willReturnCallback(static function () use ($payload) {
				$stream = fopen('php://memory', 'w+b');
				fwrite($stream, $payload);
				rewind($stream);
				return $stream;
			});
		$config = $this->createMock(IConfig::class);
		$config->expects($this->once())->method('getAppValue')->with('theming', 'logoMime', '')
			->willReturn($size === null ? '' : 'image/png');
		$manager = new class ($file) {
			/** @param ISimpleFile $file configured fixture logo */
			public function __construct(private ISimpleFile $file) {}

			/** @param string $key requested asset @param bool $useSvg preserve the original @return ISimpleFile logo */
			public function getImage(string $key, bool $useSvg): ISimpleFile {
				TestCase::assertSame('logo', $key);
				TestCase::assertTrue($useSvg);
				return $this->file;
			}
		};
		$branding = new ThemingBranding($defaults, $config, static fn () => $manager);
		self::assertSame([
			'name' => 'My cloud',
			'accent' => '#ffeb3b',
			'logo' => $render ? 'data:image/png;base64,' . base64_encode($payload) : null,
		], $branding->current());
	}
}
