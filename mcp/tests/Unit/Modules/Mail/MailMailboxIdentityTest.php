<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use InvalidArgumentException;
use OCA\Mcp\Access\ResourceScope\Identity\CompositeIdentity;
use PHPUnit\Framework\TestCase;

/** Mailbox identities preserve both native ids exactly, independent of paths and IMAP generations. */
final class MailMailboxIdentityTest extends TestCase {
	/** @return void only canonical positive decimal components are accepted */
	public function testMailboxComponentsAreNeverNormalized(): void {
		$identity = new CompositeIdentity();
		self::assertSame('mailbox:12:34', CompositeIdentity::mailbox('12', '34'));
		self::assertTrue($identity->accepts('mailbox:9223372036854775807:9223372036854775807'));
		foreach (['mailbox:0:1', 'mailbox:1:0', 'mailbox:01:2', 'mailbox:1:02', 'mailbox:1:2:3',
			'mailbox:1:INBOX', 'mailbox:1:*', 'mailbox:+1:2', 'mailbox:1:9223372036854775808', "mailbox:1:2\n"] as $id) {
			self::assertFalse($identity->accepts($id), bin2hex($id));
		}
	}

	/** @return void mixed selections have a deterministic numeric order without changing account order */
	public function testMixedOrderUsesAccountThenCollectionTypeThenMailbox(): void {
		$ids = ['mailbox:12:2', 'mailbox:2:12', 'account:12', 'mailbox:2:2', 'account:2'];
		usort($ids, (new CompositeIdentity())->compare(...));
		self::assertSame(['account:2', 'mailbox:2:2', 'mailbox:2:12', 'account:12', 'mailbox:12:2'], $ids);
	}

	/** @return void callers cannot repair malformed components by building the composite */
	public function testBuilderRejectsNoncanonicalMailbox(): void {
		$this->expectException(InvalidArgumentException::class);
		CompositeIdentity::mailbox('12', '034');
	}
}
