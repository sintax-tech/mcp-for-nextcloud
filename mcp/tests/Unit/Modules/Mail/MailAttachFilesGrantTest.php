<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Access\Grants\{GrantCatalog, GrantPolicy};
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use PHPUnit\Framework\TestCase;

/** Draft operations are opt-in for each actor. */
final class MailAttachFilesGrantTest extends TestCase {
	/** @return void Drafts and their attachments use the denied-by-default draft grant. */
	public function testDraftGrantRemainsDeniedUnlessExplicitlyAllowed(): void {
		self::assertNotContains('attach_files', GrantCatalog::CATALOG['mail']);
		self::assertFalse(GrantPolicy::defaultGranted('mail', 'draft'));
		$policy = InMemoryConfig::policy((new InMemoryConfig())->mock($this), new InMemoryOAuthStore());
		self::assertFalse($policy->granted('alice', 'mail', 'draft'));
		$policy->setGrant('alice', 'mail', 'draft', true);
		self::assertTrue($policy->granted('alice', 'mail', 'draft'));
		self::assertFalse($policy->granted('bob', 'mail', 'draft'));
	}
}
