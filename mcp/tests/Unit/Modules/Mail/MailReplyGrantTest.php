<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Access\Grants\GrantCatalog;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Mail\Tools\ReplyMessage;
use OCA\Mcp\Tests\Unit\ArrayGroupBackend;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use PHPUnit\Framework\TestCase;

/**
 * mail.reply (1.5.0) is a new grant: denied on a clean installation, still denied after an upgrade for a user and a
 * group that had every earlier Mail operation (sending and saving included), never written by reading the saved
 * policy, and only an explicit grant of that operation allows it; mail.send never answers a message.
 */
final class MailReplyGrantTest extends TestCase {
	/** Mail operations published before 1.5.0. */
	private const LEGACY = ['read', 'messages', 'attachments', 'flags', 'move', 'draft', 'send', 'save'];

	/**
	 * @return void the operation is the one the reply tool is admitted by, appended last, and denied by default
	 */
	public function testNewOperationIsCatalogedAndDeniedByDefault(): void {
		self::assertSame('reply', ReplyMessage::definition()->operation);
		self::assertSame(['mail.reply'], ReplyMessage::definition()->requires);
		self::assertSame([...self::LEGACY, 'reply', 'attach_files', 'tags'], GrantCatalog::CATALOG['mail']);
		self::assertTrue(GrantPolicy::inCatalog('mail', 'reply'));
		self::assertFalse(GrantPolicy::defaultGranted('mail', 'reply'));
		$data = new InMemoryConfig();
		self::assertFalse(InMemoryConfig::policy($data->mock($this), new InMemoryOAuthStore())->granted('alice', 'mail', 'reply'));
		self::assertSame([], $data->user);
	}

	/**
	 * @return void a user and a group saved with every earlier Mail operation keep them all and stay denied for the new
	 *              one, and reading the policy rewrites nothing
	 */
	public function testUpgradeKeepsEveryEarlierMailOperationWithoutTheNewOne(): void {
		$data = new InMemoryConfig();
		$data->groupBackends = [new ArrayGroupBackend(static fn (): array => ['team' => ['bob']])];
		$config = $data->mock($this);
		$policy = InMemoryConfig::policy($config, new InMemoryOAuthStore());
		foreach (self::LEGACY as $operation) {
			$policy->setGrant('alice', 'mail', $operation, true);
		}
		InMemoryConfig::groupPolicy($config, 'team', ['mail' => self::LEGACY]);
		$db = InMemoryConfig::groupDatabase($config)->dbal;
		$rows = $db->fetchAllAssociative('SELECT * FROM mcp_group_grants ORDER BY module, operation');
		$saved = [$data->user, $data->app, $data->revision, $data->authEpoch];
		$state = $policy->forUsers(['alice', 'bob']);
		foreach (['alice', 'bob'] as $uid) {
			foreach (self::LEGACY as $operation) {
				self::assertTrue($policy->granted($uid, 'mail', $operation), $uid . ' ' . $operation);
			}
			self::assertFalse($state[$uid]['grants']['mail']['reply'], $uid);
			self::assertFalse($policy->granted($uid, 'mail', 'reply'), $uid);
		}
		self::assertSame($saved, [$data->user, $data->app, $data->revision, $data->authEpoch]);
		self::assertSame($rows, $db->fetchAllAssociative('SELECT * FROM mcp_group_grants ORDER BY module, operation'));
	}

	/**
	 * @return void an explicit grant allows that user only, implies no other operation, and revoking it denies again
	 */
	public function testOnlyAnExplicitGrantAllowsIt(): void {
		$data = new InMemoryConfig();
		$policy = InMemoryConfig::policy($data->mock($this), new InMemoryOAuthStore());
		$policy->setGrant('alice', 'mail', 'reply', true);
		self::assertTrue($policy->granted('alice', 'mail', 'reply'));
		self::assertFalse($policy->granted('bob', 'mail', 'reply'));
		self::assertFalse($policy->granted('alice', 'mail', 'messages'), 'mail.reply alone never grants reading messages');
		self::assertFalse($policy->granted('alice', 'mail', 'send'), 'mail.reply alone never grants sending');
		$policy->setGrant('alice', 'mail', 'reply', false);
		self::assertFalse($policy->granted('alice', 'mail', 'reply'));
	}

	/**
	 * @return void the admin page keeps reply in its own tier after saving and before attaching Files, among the writes that
	 *              warn before being granted
	 */
	public function testAdminLevelsKeepReplyBeforeTheNewAttachmentLevel(): void {
		$source = (string)file_get_contents(dirname(__DIR__, 4) . '/src/admin/access/levels/mail.js');
		self::assertSame(1, preg_match('/catalog\.tiers\.mail = (\[.*\])/', $source, $match));
		$tiers = json_decode(str_replace("'", '"', $match[1]), true, flags: JSON_THROW_ON_ERROR);
		self::assertSame(['reply'], $tiers[count($tiers) - 3]);
		self::assertSame([], array_values(array_filter(array_slice($tiers, 0, -3), static fn (array $tier): bool => in_array('reply', $tier, true))));
		self::assertMatchesRegularExpression("/const WRITE_OPERATIONS = \\[[^\\]]*'reply'[^\\]]*\\]/", $source);
	}
}
