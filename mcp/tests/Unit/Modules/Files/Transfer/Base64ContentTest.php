<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Transfer;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Presentation\TransferMessages;
use OCA\Mcp\Modules\Files\Transfer\Base64Content;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Strict RFC 4648 base64: exact bytes for the standard form, one refusal for everything else, size before decoding. */
final class Base64ContentTest extends TestCase {
	/** @return void every padding length and every byte value survive */
	public function testDecodesExactBytes(): void {
		$all = implode('', array_map('chr', range(0, 255)));
		foreach (['a', 'ab', 'abc', "\0", $all, $all . 'x'] as $bytes) {
			self::assertSame($bytes, Base64Content::decode(base64_encode($bytes), 1000));
		}
	}

	/**
	 * @param string $encoded text that is not strict base64
	 * @return void
	 */
	#[DataProvider('invalid')]
	public function testRefusesAnythingElse(string $encoded): void {
		$this->expectExceptionObject(new ToolFailure(TransferMessages::invalidBase64()));
		Base64Content::decode($encoded, 1000);
	}

	/** @return array<string, array{string}> */
	public static function invalid(): array {
		return ['empty' => [''], 'space' => ['YWJj ZGVm'], 'four spaces' => ['YWJj    ZGVm'], 'line break' => ["YWJj\nZGVm"], 'wrapped' => ["YWJj\r\n\r\nZGVm"],
			'trailing break' => ["YWJj\n"], 'no padding' => ['YWI'], 'only padding' => ['===='], 'double padding' => ['YQ===' . '==='],
			'padding inside' => ['YQ==YWJj'], 'three padding' => ['Y==='], 'url alphabet' => ['-_-_'], 'data prefix' => ['data:;base64,YWJj'],
			'trailing bits, one byte' => ['YR=='], 'trailing bits, two bytes' => ['YWJ='], 'not text' => ["\xff\xff\xff\xff"]];
	}

	/** @return void the limit is on the decoded size, to the byte, and is refused from the length alone */
	public function testLimitIsTheDecodedSize(): void {
		foreach ([9, 10, 11] as $size) {
			self::assertSame(str_repeat('x', $size), Base64Content::decode(base64_encode(str_repeat('x', $size)), $size));
			try {
				Base64Content::decode(base64_encode(str_repeat('x', $size + 1)), $size);
				self::fail('Accepted over the limit');
			} catch (ToolFailure $e) {
				self::assertSame(TransferMessages::tooLargeToReceive($size), $e->getMessage());
			}
		}
		$this->expectExceptionObject(new ToolFailure(TransferMessages::tooLargeToReceive(10)));
		Base64Content::decode(str_repeat(' ', 100), 10);
	}
}
