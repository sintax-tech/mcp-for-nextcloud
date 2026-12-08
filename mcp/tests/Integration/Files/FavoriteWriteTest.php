<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Files;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
use OCA\Mcp\Tests\Integration\Support\McpClient;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\ITagManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;

/** Real HTTP app-password and OAuth flow on both pins: personal true/false on files, folders and a read-only share. */
final class FavoriteWriteTest extends IntegrationTestCase {
	/** @var list<IUser> disposable users */
	private array $users = [];
	/** @var list<IShare> disposable shares */
	private array $shares = [];
	/** @var list<ISystemTag> disposable exclusion tags */
	private array $tags = [];
	/** @var array<string,string|null> changed global configuration, restored after the test */
	private array $saved = [];

	/** @return void restore global switches and remove only this test's shares, tags and users */
	protected function tearDown(): void {
		foreach ($this->shares as $share) { Server::get(IShareManager::class)->deleteShare($share); }
		$config = Server::get(IConfig::class);
		foreach ($this->saved as $key => $value) {
			$value === null ? $config->deleteAppValue('mcp', $key) : $config->setAppValue('mcp', $key, $value);
		}
		if ($this->tags !== []) { Server::get(ISystemTagManager::class)->deleteTags(array_map(static fn (ISystemTag $tag): string => $tag->getId(), $this->tags)); }
		foreach ($this->users as $user) { $user->delete(); }
		parent::tearDown();
	}

	/** @return void no-op, opt-in grant, real native read-back, revoked grant and exclusion; the owner and bytes stay intact */
	public function testChangesOnlyTheActorsFavoritesThroughAConfirmedPlan(): void {
		$alice = $this->user(); $bob = $this->user();
		$config = Server::get(IConfig::class);
		foreach ([GrantPolicy::SERVICE_KEY, VisibilityGuard::CONFIG_KEY] as $key) {
			$value = $config->getAppValue('mcp', $key, "\0");
			$this->saved[$key] = $value === "\0" ? null : $value;
		}
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true); $policy->setEligible($alice->getUID(), true); $policy->setConnected($alice->getUID(), true);
		foreach (['read', 'edit', 'create', 'move', 'restore', 'share', 'link', 'delete', 'tags', 'comments', 'move_across'] as $operation) {
			$policy->setGrant($alice->getUID(), 'files', $operation, true);
		}
		$roots = Server::get(IRootFolder::class);
		$home = $roots->getUserFolder($alice->getUID());
		$suffix = bin2hex(random_bytes(4));
		$file = $home->newFile('favorite-' . $suffix . '.txt', 'unchanged content');
		$folder = $home->newFolder('favorite-folder-' . $suffix);
		$sharedFolder = $roots->getUserFolder($bob->getUID())->newFolder('received-folder-' . $suffix);
		$received = $sharedFolder->newFile('received-' . $suffix . '.txt', 'owner content');
		$share = Server::get(IShareManager::class)->newShare();
		$share->setNode($sharedFolder)->setShareType(IShare::TYPE_USER)->setSharedWith($alice->getUID())->setSharedBy($bob->getUID())
			->setPermissions(\OCP\Constants::PERMISSION_READ);
		$manager = Server::get(IShareManager::class);
		$this->shares[] = $created = $manager->createShare($share);
		// Re-read and persist the fixture ACL as the existing native sharing integration does.
		$readOnly = $manager->getShareById($created->getFullId());
		$readOnly->setPermissions(\OCP\Constants::PERMISSION_READ);
		$manager->updateShare($readOnly);
		self::assertSame(\OCP\Constants::PERMISSION_READ, $manager->getShareById($created->getFullId())->getPermissions(),
			'the persisted native share has READ only, before any recipient request');
		self::assertTrue(Server::get(ITagManager::class)->load('files', [], false, $bob->getUID())->addToFavorites($received->getId()));
		$this->tags[] = $hidden = Server::get(ISystemTagManager::class)->createTag('mcp-it-favorite-exclusion-' . $suffix, true, true);
		$config->setAppValue('mcp', VisibilityGuard::CONFIG_KEY, json_encode([$hidden->getId()], JSON_THROW_ON_ERROR));
		$excluded = $home->newFile('hidden-' . $suffix . '.txt', 'hidden');
		Server::get(ISystemTagObjectMapper::class)->assignTags((string)$excluded->getId(), 'files', [$hidden->getId()]);
		$filePath = '/' . $file->getName();

		foreach ([LoginFactory::basic($alice->getUID()), LoginFactory::bearer($alice->getUID())] as $credential) {
			$client = new McpClient($credential);
			$policy->setGrant($alice->getUID(), 'files', 'favorites', false);
			self::assertFalse($client->tool('files_set_favorite', ['path' => $filePath, 'favorite' => true])->ok(), 'an existing read/edit/full policy does not grant favorites');
			$policy->setGrant($alice->getUID(), 'files', 'favorites', true);
			$listed = $client->tool('files_list', ['path' => '/']);
			self::assertTrue($listed->ok(), $listed->describe());
			$mounts = array_values(array_filter($listed->json(), static fn (array $entry): bool => $entry['name'] === $sharedFolder->getName()));
			self::assertCount(1, $mounts, 'the native received folder mount is visible; ' . (count($mounts) === 1 ? '' : FavoriteShareDiagnostics::describe($created->getFullId(), $bob->getUID(), $alice->getUID(), $sharedFolder->getName())));
			// Mount roots carry synthetic rename/unmount bits. A child has the actual READ-only content ACL.
			$inside = $client->tool('files_list', ['path' => $mounts[0]['path']]);
			self::assertTrue($inside->ok(), $inside->describe());
			$receivedEntries = array_values(array_filter($inside->json(), static fn (array $entry): bool => $entry['name'] === $received->getName()));
			self::assertCount(1, $receivedEntries, 'the native received child is visible');
			self::assertSame([$bob->getUID(), 'shared'], [$receivedEntries[0]['access']['owner'], $receivedEntries[0]['access']['scope']],
				'the listed entry is the received child, not an owner-side node');
			self::assertFalse($receivedEntries[0]['access']['permissions']['update'], json_encode($receivedEntries[0]['access'], JSON_THROW_ON_ERROR));
			foreach ([[$filePath, (int)$file->getId()], ['/' . $folder->getName(), (int)$folder->getId()], [$receivedEntries[0]['path'], (int)$received->getId()]] as [$path, $id]) {
				foreach ([true, false] as $favorite) {
					$args = ['path' => $path, 'favorite' => $favorite];
					$before = $this->ids($alice);
					$plan = $client->tool('files_set_favorite', $args);
					self::assertTrue($plan->ok(), $plan->describe());
					self::assertSame([!$favorite, $favorite, true], [$plan->structured()['favorite_now'], $plan->structured()['favorite_after'], $plan->structured()['personal_only']]);
					self::assertSame($before, $this->ids($alice), 'the plan has no favorite effect');
					$confirmed = $args + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']];
					$done = $client->tool('files_set_favorite', $confirmed);
					self::assertTrue($done->ok(), $done->describe());
					self::assertSame(['changed', true, $favorite, true], [$done->json()['outcome'], $done->json()['changed'], $done->json()['favorite'], $done->json()['verified']]);
					self::assertSame($favorite, in_array($id, $this->ids($alice), true));
					$noopPlan = $client->tool('files_set_favorite', $args);
					self::assertTrue($noopPlan->ok(), $noopPlan->describe());
					self::assertTrue($noopPlan->structured()['nothing_to_do']);
					$noop = $client->tool('files_set_favorite', $args + ['confirm' => true, 'plan_state' => $noopPlan->structured()['plan_state']]);
					self::assertTrue($noop->ok(), $noop->describe());
					self::assertSame(['nothing_to_do', false, $favorite], [$noop->json()['outcome'], $noop->json()['changed'], $noop->json()['favorite']]);
					self::assertSame([(int)$received->getId()], $this->ids($bob), 'the share owner stays untouched');
				}
			}
			$args = ['path' => $filePath, 'favorite' => true];
			$plan = $client->tool('files_set_favorite', $args);
			self::assertTrue($plan->ok(), $plan->describe());
			$policy->setGrant($alice->getUID(), 'files', 'favorites', false);
			self::assertFalse($client->tool('files_set_favorite', $args + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']])->ok());
			self::assertNotContains((int)$file->getId(), $this->ids($alice));
			$policy->setGrant($alice->getUID(), 'files', 'favorites', true);
			$refusals = [];
			foreach (['/' . $excluded->getName(), '/missing-' . $suffix] as $path) {
				foreach ([[], ['confirm' => true, 'plan_state' => str_repeat('a', 64)]] as $confirm) {
					$refused = $client->tool('files_set_favorite', ['path' => $path, 'favorite' => true] + $confirm);
					self::assertFalse($refused->ok(), $refused->describe());
					$refusals[] = $refused->text();
				}
			}
			self::assertCount(1, array_unique($refusals), 'hidden and missing have the same refusal');
		}
		self::assertSame('unchanged content', $file->getContent());
		self::assertSame('owner content', $received->getContent());
	}

	/** @param IUser $user actor @return list<int> native favorites from a fresh store */
	private function ids(IUser $user): array {
		$ids = Server::get(ITagManager::class)->load('files', [], false, $user->getUID())->getFavorites();
		self::assertIsArray($ids);
		$ids = array_map('intval', $ids); sort($ids);
		return $ids;
	}

	/** @return IUser fresh disposable user */
	private function user(): IUser {
		$user = Server::get(IUserManager::class)->createUser('mcp-it-fav-write-' . bin2hex(random_bytes(4)), bin2hex(random_bytes(24)));
		self::assertInstanceOf(IUser::class, $user);
		return $this->users[] = $user;
	}
}
