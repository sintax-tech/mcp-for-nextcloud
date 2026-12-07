<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Collectives;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\{OAuthConsentSession, OAuthWriteLifecycle};
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** All seven Collectives writes through real HTTP OAuth, with fresh native page, Files and Teams observations. */
#[Group('collectives')]
final class WritesOAuthHttpTest extends OAuthAccountTestCase {
	/** @return void Own collective, membership lifecycle and page create/edit/move; the other private collective stays intact. */
	public function testOAuthCollectiveMembersAndPagesMatchTheNativeApps(): void {
		if (getenv('MCP_IT_WITH_COLLECTIVES') !== '1') { self::markTestSkipped('Q3 Collectives requires the pinned opt-in cell; no OAuth proof outside it'); }
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$other = null;
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$other = Server::get(IUserManager::class)->createUser('mcp-it-gen-' . bin2hex(random_bytes(6)), bin2hex(random_bytes(24))) ?: null;
			self::assertInstanceOf(\OCP\IUser::class, $other);
			// The native browser prerequisite, only for the two fresh users; their preferences disappear with their accounts.
			foreach ([$this->uid, $other->getUID()] as $uid) { Server::get(IConfig::class)->setUserValue($uid, 'collectives', 'user_folder', '/.Collectives'); }
			$foreign = OAuthCollectivesFixture::run($other->getUID(), 'seed')['id'];
			$snapshot = fn (): array => [OAuthCollectivesFixture::run($this->uid, 'snapshot'), OAuthCollectivesFixture::run($other->getUID(), 'snapshot')];
			$privateBefore = $snapshot()[1];
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$name = 'Q3 ' . $this->uid . ' OAuth';
			$made = $flow->confirm('collectives_create_collective', ['name' => $name], 'collectives', 'collective.create', $snapshot)->json();
			self::assertSame('applied', $made['status']);
			self::assertFalse($made['adopted_existing_team']);
			$cid = (int)$made['collective']['id'];
			$state = $snapshot()[0];
			self::assertSame([$name => $cid], $state['collectives']);
			$ownerKey = '1:' . $this->uid;
			self::assertSame([$ownerKey], array_keys($state['members'][$cid]));
			self::assertSame(9, $state['members'][$cid][$ownerKey]['level']);
			$ownerMembership = $state['members'][$cid][$ownerKey]['id'];
			$flow->confirm('collectives_add_member', ['collective_id' => $cid, 'type' => 'user', 'id' => $other->getUID()], 'collectives', 'members', $snapshot);
			$members = $snapshot()[0]['members'][$cid];
			$key = '1:' . $other->getUID();
			self::assertSame([1, 'Member'], [$members[$key]['level'], $members[$key]['status']]);
			$member = $members[$key]['id'];
			$flow->confirm('collectives_set_member_level', ['collective_id' => $cid, 'member_id' => $member, 'level' => 'moderator'], 'collectives', 'members', $snapshot);
			self::assertSame(4, $snapshot()[0]['members'][$cid][$key]['level']);
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'collectives', 'members', true);
			$before = $snapshot();
			OAuthRefusal::tool($client->tool('collectives_remove_member', ['collective_id' => $cid, 'member_id' => $ownerMembership]));
			self::assertSame($before, $snapshot());
			$flow->confirm('collectives_remove_member', ['collective_id' => $cid, 'member_id' => $member], 'collectives', 'members', $snapshot);
			self::assertSame($state['members'][$cid], $snapshot()[0]['members'][$cid]);
			self::assertSame($privateBefore, $snapshot()[1], 'Other owner returns to the same private native state after explicit removal');
			$made = $flow->confirm('collectives_create', ['collective_id' => $cid, 'parent_id' => 0, 'title' => 'Q3 runbook'], 'collectives', 'create', $snapshot)->json();
			self::assertSame('applied', $made['status']);
			$page = (int)$made['page']['id'];
			$target = ['collective_id' => $cid, 'page_id' => $page];
			$read = fn (): array => OAuthCollectivesFixture::run($this->uid, 'page', $target);
			$initial = $read();
			self::assertSame('Q3 runbook', $initial['page']['title']);
			$landing = $initial['page']['parentId'];
			self::assertGreaterThan(0, $landing);
			$flow->confirm('collectives_edit', $target + ['content' => "# Q3 OAuth\nOriginal.", 'etag' => $initial['etag']], 'collectives', 'edit', $snapshot);
			self::assertSame("# Q3 OAuth\nOriginal.", $read()['content']);
			self::assertSame($this->uid, $read()['page']['lastUserId']);
			$flow->confirm('collectives_edit', $target + ['append' => 'Second.', 'etag' => $read()['etag']], 'collectives', 'edit', $snapshot);
			self::assertSame("# Q3 OAuth\nOriginal.\nSecond.", $read()['content']);
			$flow->confirm('collectives_edit', $target + ['old' => 'Original.', 'new' => 'Revised.', 'etag' => $read()['etag']], 'collectives', 'edit', $snapshot);
			self::assertSame("# Q3 OAuth\nRevised.\nSecond.", $read()['content']);
			$policy->setGrant($this->uid, 'collectives', 'edit', true);
			$args = $target + ['append' => 'Must not run stale.', 'etag' => $read()['etag']];
			$plan = $client->tool('collectives_edit', $args);
			self::assertTrue($plan->ok(), $plan->describe());
			OAuthCollectivesFixture::run($this->uid, 'change-page', $target + ['content' => 'Q3 native concurrent change']);
			$current = $read();
			self::assertSame('Q3 native concurrent change', $current['content'], 'The native concurrent write completed');
			$before = $snapshot();
			$stale = $client->tool('collectives_edit', $args + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']]);
			// Both strings have 27 bytes: local storage can keep the ETag within one mtime second.
			// A changed ETag refuses; unchanged ETag plus changed bytes returns a new approval plan, never a write.
			if ($current['etag'] !== $args['etag']) {
				OAuthRefusal::toolText($stale, 'The page changed since it was read; nothing was written.');
			} else {
				OAuthRefusal::replanned($stale, 'collectives_edit', $plan->structured()['plan_state']);
				self::assertSame($current['etag'], $stale->structured()['etag']);
			}
			self::assertSame($before, $snapshot());
			$parent = OAuthCollectivesFixture::run($this->uid, 'seed-page', ['collective_id' => $cid, 'parent_id' => $landing, 'title' => 'Q3 destination'])['id'];
			$bytes = $read()['content'];
			$flow->confirm('collectives_move', $target + ['parent_id' => $parent, 'index' => 0], 'collectives', 'move', $snapshot);
			$moved = $read();
			self::assertSame($parent, $moved['page']['parentId']);
			self::assertSame($page, $moved['page']['id']);
			self::assertSame($bytes, $moved['content']);
			$parentRead = OAuthCollectivesFixture::run($this->uid, 'page', ['collective_id' => $cid, 'page_id' => $parent]);
			self::assertSame([$page], $parentRead['page']['subpageOrder']);
			$before = $snapshot();
			$policy->setGrant($this->uid, 'collectives', 'create', true);
			OAuthRefusal::tool($client->tool('collectives_create', ['collective_id' => $foreign, 'parent_id' => 0, 'title' => 'Refused']));
			$policy->setGrant($this->uid, 'collectives', 'move', true);
			OAuthRefusal::tool($client->tool('collectives_move', $target + ['parent_id' => $page]));
			self::assertSame($before, $snapshot());
			self::assertSame($privateBefore, $snapshot()[1], 'The other private collective, memberships and Files are intact');
		} catch (\Throwable $error) { $failure = $error; throw $error; }
		finally {
			$primary = $failure;
			foreach (array_filter([$this->uid, $other?->getUID()]) as $uid) {
				try { self::assertTrue(OAuthCollectivesFixture::run($uid, 'cleanup')['cleaned']); }
				catch (\Throwable $cleanup) { $failure ??= $cleanup; self::record($cleanup); }
			}
			try { $other?->delete(); }
			catch (\Throwable $cleanup) { $failure ??= $cleanup; self::record($cleanup); }
			$session->close($failure);
			if ($primary === null && $failure !== null) { throw $failure; }
		}
	}

	/** @param \Throwable $error Native cleanup error. @return void No contents, paths or native error messages are printed. */
	private static function record(\Throwable $error): void {
		@file_put_contents('/tmp/mcp-it-observations.txt', sprintf("[Q3 Collectives cleanup] class=%s code=%s\n", $error::class, (string)$error->getCode()), FILE_APPEND);
	}
}
