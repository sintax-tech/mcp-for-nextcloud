<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Access\Grants\{GrantCatalog, GrantPolicy};
use OCA\Mcp\Tests\Unit\{ArrayGroupBackend, InMemoryConfig};
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use PHPUnit\Framework\TestCase;

/** Upgrade never grants the new outbound Files disclosure permission. */
final class MailAttachFilesGrantTest extends TestCase {
	/** @return void New installs and users/groups with every earlier Mail operation still deny attach_files. */
	public function testFreshAndUpgradedPoliciesKeepAttachmentsDenied(): void {
		self::assertContains('attach_files', GrantCatalog::CATALOG['mail']);
		self::assertFalse(GrantPolicy::defaultGranted('mail', 'attach_files'));
		$data = new InMemoryConfig();
		$data->groupBackends = [new ArrayGroupBackend(static fn (): array => ['team' => ['bob']])];
		$config = $data->mock($this);
		$policy = InMemoryConfig::policy($config, new InMemoryOAuthStore());
		self::assertFalse($policy->granted('alice', 'mail', 'attach_files'));
		$legacy = ['read', 'messages', 'attachments', 'flags', 'move', 'draft', 'send', 'save', 'reply'];
		foreach ($legacy as $operation) { $policy->setGrant('alice', 'mail', $operation, true); }
		InMemoryConfig::groupPolicy($config, 'team', ['mail' => $legacy]);
		$before = [$data->user, $data->app, $data->revision, $data->authEpoch];
		self::assertFalse($policy->granted('alice', 'mail', 'attach_files'));
		self::assertFalse($policy->granted('bob', 'mail', 'attach_files'));
		self::assertSame($before, [$data->user, $data->app, $data->revision, $data->authEpoch]);
		$policy->setGrant('alice', 'mail', 'attach_files', true);
		self::assertTrue($policy->granted('alice', 'mail', 'attach_files'));
		self::assertFalse($policy->granted('bob', 'mail', 'attach_files'));
	}
}
