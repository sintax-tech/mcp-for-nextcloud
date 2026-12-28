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
	/** @return void 512 KiB without a preference, in a body that holds it with every slash escaped */
	public function testDefault(): void {
		$limit = $this->limit([]);
		self::assertSame(524288, $limit->configured());
		self::assertSame(524288, $limit->bytes());
		self::assertSame(1463640, $limit->bodyBytes());
		self::assertSame(1048576, $this->limit([InlineTransferLimit::KEY => '1024'])->bodyBytes(), 'never less than 1 MiB');
	}

	/** @return void the administrator value applies, invalid ones fall back and none passes the fixed maximum */
	public function testConfigured(): void {
		self::assertSame(1000, $this->limit([InlineTransferLimit::KEY => '1000'])->bytes());
		foreach (['0', '-1', 'x', ''] as $invalid) {
			self::assertSame(524288, $this->limit([InlineTransferLimit::KEY => $invalid])->configured(), $invalid);
		}
		self::assertSame(4194304, $this->limit([InlineTransferLimit::KEY => '99999999999'])->configured());
	}

	/** @return void never above the checkout limit */
	public function testNeverAboveTheCheckoutLimit(): void {
		self::assertSame(2000, $this->limit([InlineTransferLimit::KEY => '1048576', UploadSizeLimit::KEY => '2000'])->bytes());
	}

	/**
	 * @param int $bytes configured limit
	 * @return void a file of exactly the effective limit fits even when each base64 character is a slash and json_encode escapes it
	 */
	#[DataProvider('ceilings')]
	public function testDefaultJsonEncodingFitsAtTheCeiling(int $bytes): void {
		// post_max_size of the PHP that runs the test may lower the configured limit, as on a server.
		$limit = $this->limit([InlineTransferLimit::KEY => (string)$bytes]);
		$bytes = $limit->bytes();
		$content = base64_encode(str_repeat("\xff", $bytes));
		self::assertGreaterThanOrEqual(intdiv($bytes, 3) * 4, strspn($content, '/'));
		$body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'files_replace_base64',
			'arguments' => ['path' => '/' . str_repeat('é/', 2000), 'content_base64' => $content, 'etag' => str_repeat('a', 40), 'confirm' => true]]]);
		self::assertStringContainsString('\\/\\/', $body);
		self::assertLessThanOrEqual($limit->bodyBytes(), strlen($body));
	}

	/** @return array<string, array{int}> */
	public static function ceilings(): array {
		return ['default' => [InlineTransferLimit::DEFAULT_BYTES], 'maximum' => [InlineTransferLimit::MAX_BYTES], 'maximum, padded' => [InlineTransferLimit::MAX_BYTES - 1]];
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
