<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Mail\Tools\ReplyMessage;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use PHPUnit\Framework\TestCase;

/** Direct reply remains available under the same denied-by-default operation as other sends. */
final class MailReplyGrantTest extends TestCase {
	/** @return void The native reply capability remains, and send does not imply read. */
	public function testReplyUsesSendAndStillRequiresRead(): void {
		self::assertSame('send', ReplyMessage::definition()->operation);
		self::assertSame(['mail.reply'], ReplyMessage::definition()->requires);
		self::assertFalse(GrantPolicy::defaultGranted('mail', 'send'));
		$policy = InMemoryConfig::policy((new InMemoryConfig())->mock($this), new InMemoryOAuthStore());
		self::assertFalse($policy->granted('alice', 'mail', 'send'));
		$policy->setGrant('alice', 'mail', 'send', true);
		self::assertTrue($policy->granted('alice', 'mail', 'send'));
		self::assertFalse($policy->granted('alice', 'mail', 'read'));
		self::assertFalse($policy->granted('bob', 'mail', 'send'));
		$policy->setGrant('alice', 'mail', 'send', false);
		self::assertFalse($policy->granted('alice', 'mail', 'send'));
	}
}
