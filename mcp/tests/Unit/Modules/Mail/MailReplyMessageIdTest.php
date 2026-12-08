<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Modules\Mail\Replying\MailReplyMessageId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A reply names a stored Message-ID only when it is exactly one msg-id of RFC 5322: the forms the Mail app stores,
 * quoted strings and literals included, whose `@` or space is part of them, and never an empty atom, a second id, a
 * bracket out of place, a control character or anything around the id.
 */
final class MailReplyMessageIdTest extends TestCase {
	/** @return array<string, array{string}> msg-ids a reply names as they are */
	public static function oneMessageId(): array {
		return array_map(static fn (string $id): array => [$id], [
			'dot atoms' => '<m50@example.com>',
			'every atext' => "<CAH+x_1.y=z!#$%&'*/?^`{|}~-@mail.gmail.com>",
			'literal with @' => '<a@[host@literal]>',
			'IPv4 literal' => '<a@[127.0.0.1]>',
			'IPv6 literal' => '<a@[IPv6:2001:db8::1]>',
			'quoted @' => '<"a@b"@example.com>',
			'quoted space' => '<"a b"@example.com>',
			'quoted pair' => '<"a\\"b"@example.com>',
			'obsolete words' => '<"a".b@example.com>',
			'longest' => '<' . str_repeat('a', 984) . '@example.com>',
		]);
	}

	/** @return array<string, array{string}> values a reply refuses, without extracting or rewriting anything */
	public static function notOneMessageId(): array {
		return array_map(static fn (string $id): array => [$id], [
			'empty' => '',
			'no brackets' => 'a@example.com',
			'garbage' => 'not-a-message-id',
			'no @' => '<ab>',
			'two @' => '<a@b@example.com>',
			'two ids' => '<one@example.com><two@example.com>',
			'two ids with space' => '<one@example.com> <two@example.com>',
			'open bracket' => '<a@example.com',
			'double brackets' => '<<a@example.com>>',
			'empty atom' => '<a..b@example.com>',
			'leading dot' => '<.a@example.com>',
			'trailing dot right' => '<a@example.com.>',
			'space unquoted' => '<a b@example.com>',
			'CR/LF inside' => "<a@example.com>\r\nBcc: spy@example.com",
			'CR/LF before' => "\r\n<a@example.com>",
			'tab in quotes' => "<\"a\tb\"@example.com>",
			'unclosed quote' => '<"a@example.com>',
			'bracket in literal' => '<a@[a[b]>',
			'comment' => '<a(c)@example.com>',
			'non ASCII' => '<á@example.com>',
			'too long' => '<' . str_repeat('a', 985) . '@example.com>',
		]);
	}

	/**
	 * @param string $id a stored Message-ID
	 * @return void
	 */
	#[DataProvider('oneMessageId')]
	public function testOneMessageIdIsNamedAsItIs(string $id): void {
		self::assertTrue(MailReplyMessageId::isOne($id));
	}

	/**
	 * @param string $id a stored value
	 * @return void
	 */
	#[DataProvider('notOneMessageId')]
	public function testAnythingElseIsRefused(string $id): void {
		self::assertFalse(MailReplyMessageId::isOne($id));
	}
}
