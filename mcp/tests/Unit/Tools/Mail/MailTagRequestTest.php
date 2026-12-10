<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Mail;

use OCA\Mcp\Modules\Mail\Tagging\MailTagRequest;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Explicit additions and removals never toggle, overlap or create a tag. */
final class MailTagRequestTest extends TestCase {
	/** @return void Sorted identifiers make equivalent requests share a plan. */
	public function testExplicitListsAreNormalized(): void {
		$request = MailTagRequest::from(['add' => [8, 2], 'remove' => [3]]);
		self::assertSame([2, 8], $request->add);
		self::assertSame([3], $request->remove);
		self::assertSame([2, 8], $request->after([3, 8]));
	}

	/** @return iterable<string,array{array<string,mixed>}> Invalid requests. */
	public static function invalid(): iterable {
		yield 'empty' => [[]];
		yield 'empty lists' => [['add' => [], 'remove' => []]];
		yield 'overlap' => [['add' => [1], 'remove' => [1]]];
		yield 'duplicate' => [['add' => [1, 1]]];
		yield 'zero' => [['add' => [0]]];
		yield 'string' => [['add' => ['1']]];
		yield 'too many' => [['add' => range(1, 21)]];
	}

	/** @param array<string,mixed> $arguments Bad request. @return void No preview of an ambiguous change. */
	#[DataProvider('invalid')]
	public function testInvalidRequestsAreRefused(array $arguments): void {
		$this->expectException(ArgumentValidationException::class);
		MailTagRequest::from($arguments);
	}
}
