<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Access\Grants\{GrantPolicy, GrantCatalog};
use OCA\Mcp\Modules\Mail\Tools\{ListTags, SetTags};
use OCA\Mcp\Tests\Unit\{InMemoryConfig, ArrayGroupBackend};
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use PHPUnit\Framework\TestCase;

/** New tag writes remain denied to saved users and groups after an upgrade. */
final class MailTagsGrantTest extends TestCase {
	/** @return void Reading and writing tags require their independent operations. */
	public function testToolsBindBothRequiredGrants(): void {
		self::assertFalse(GrantPolicy::defaultGranted('mail', 'tags'));
		self::assertContains('tags', GrantCatalog::CATALOG['mail']);
		self::assertSame(['messages'], ListTags::definition()->grantAnyOf);
		self::assertSame('tags', SetTags::definition()->operation);
		self::assertSame(['message_id' => 'messages'], SetTags::definition()->argumentGrants);
	}

	/** @return void Existing Full policies do not silently acquire a new operation. */
	public function testSavedUserAndGroupFullStayDeniedWithoutRewriting(): void {
		$data = new InMemoryConfig();
		$data->groupBackends = [new ArrayGroupBackend(static fn (): array => ['team' => ['bob']])];
		$config = $data->mock($this);
		$policy = InMemoryConfig::policy($config, new InMemoryOAuthStore());
		$legacy = ['read', 'messages', 'attachments', 'flags', 'move', 'draft', 'send', 'save', 'reply', 'attach_files'];
		foreach ($legacy as $operation) { $policy->setGrant('alice', 'mail', $operation, true); }
		InMemoryConfig::groupPolicy($config, 'team', ['mail' => $legacy]);
		$saved = [$data->user, $data->app, $data->revision, $data->authEpoch];
		foreach (['alice', 'bob', 'new'] as $actor) { self::assertFalse($policy->granted($actor, 'mail', 'tags')); }
		self::assertSame($saved, [$data->user, $data->app, $data->revision, $data->authEpoch]);
	}
}
