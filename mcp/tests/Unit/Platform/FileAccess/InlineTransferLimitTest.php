<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Platform\FileAccess;

use OCA\Mcp\Platform\FileAccess\{InlineTransferLimit, UploadSizeLimit};
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The limit of a file inside a call: default, administrator value, fixed maximum, checkout limit and request body. */
final class InlineTransferLimitTest extends TestCase {
	/** @return void 512 KiB without a preference, in a body of exactly 1 MiB */
	public function testDefault(): void {
		$limit = $this->limit([]);
		self::assertSame(524288, $limit->configured());
		self::assertSame(524288, $limit->bytes());
		self::assertSame(1048576, $limit->bodyBytes());
	}

	/** @return void the administrator value applies, invalid ones fall back and none passes the fixed maximum */
	public function testConfigured(): void {
		self::assertSame(1000, $this->limit([InlineTransferLimit::KEY => '1000'])->bytes());
		foreach (['0', '-1', 'x', ''] as $invalid) {
			self::assertSame(524288, $this->limit([InlineTransferLimit::KEY => $invalid])->configured(), $invalid);
		}
		self::assertSame(16777216, $this->limit([InlineTransferLimit::KEY => '99999999999'])->configured());
	}

	/** @return void never above the checkout limit */
	public function testNeverAboveTheCheckoutLimit(): void {
		self::assertSame(2000, $this->limit([InlineTransferLimit::KEY => '1048576', UploadSizeLimit::KEY => '2000'])->bytes());
	}

	/**
	 * @param int $post post_max_size in bytes
	 * @return void the effective limit always fits, encoded, in the body PHP accepts
	 */
	#[DataProvider('posts')]
	public function testEncodedFileFitsInThePhpBody(int $post): void {
		$fitting = (new \ReflectionMethod(InlineTransferLimit::class, 'fitting'))->invoke(null, $post);
		$body = (new \ReflectionMethod(InlineTransferLimit::class, 'bodyFor'))->invoke(null, $fitting);
		self::assertGreaterThanOrEqual(0, $fitting);
		self::assertTrue($fitting === 0 || $body <= $post, "$fitting needs $body");
	}

	/** @return array<string, array{int}> */
	public static function posts(): array {
		return ['1 KiB' => [1024], '64 KiB' => [65536], '70000' => [70000], '1 MiB' => [1048576], '8 MiB' => [8388608], '8 MiB + 1' => [8388609]];
	}

	/**
	 * @param array<string, string> $values stored preferences
	 * @return InlineTransferLimit the limit over them
	 */
	private function limit(array $values): InlineTransferLimit {
		$config = new InMemoryConfig();
		$config->app['mcp'] = $values;
		return new InlineTransferLimit($config->mock($this));
	}
}
