<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Files;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCA\Mcp\Modules\Files\Images\ImageSearchMessages;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
use OCA\Mcp\Tests\Integration\Support\McpClient;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;

/**
 * Existing NC34/35 cells: files_search_by_tag over real HTTP (app password and OAuth), for a user and an administrator,
 * with an invisible tag of the same name as the visible one. The native search gives the administrator the files of
 * the invisible homonym too; only the files carrying the visible tag ID come out, an excluded file never does, an
 * invisible or duplicated name is refused like a missing tag, pages continue without counts, and nothing changes.
 */
final class TagSearchTest extends IntegrationTestCase {
	/** @var list<IUser> owned disposable accounts */
	private array $users = [];
	/** @var list<ISystemTag> owned tags */
	private array $tags = [];
	/** Previous MCP global switch and exclusion selection, restored after the test; null when untouched. */
	private ?array $saved = null;

	/** @return void restore the switch and the exclusion selection, then remove owned tags and accounts */
	protected function tearDown(): void {
		if ($this->saved !== null) {
			$config = Server::get(IConfig::class);
			foreach ($this->saved as $key => $value) {
				$value === null ? $config->deleteAppValue('mcp', $key) : $config->setAppValue('mcp', $key, $value);
			}
		}
		if ($this->tags !== []) {
			Server::get(ISystemTagManager::class)->deleteTags(array_map(static fn (ISystemTag $tag): string => $tag->getId(), $this->tags));
		}
		foreach ($this->users as $user) {
			$user->delete();
		}
		parent::tearDown();
	}

	/** @return void only the visible tag's files, for a user and an administrator, over both credentials */
	public function testOnlyFilesOfTheVisibleTagAreFoundEvenWithAnInvisibleHomonym(): void {
		$alice = $this->user('mcp-it-tsrch-a-');
		$admin = $this->user('mcp-it-tsrch-x-');
		Server::get(IGroupManager::class)->get('admin')?->addUser($admin);
		$config = Server::get(IConfig::class);
		$this->saved = [];
		foreach ([GrantPolicy::SERVICE_KEY, VisibilityGuard::CONFIG_KEY] as $key) {
			$this->saved[$key] = $config->getAppValue('mcp', $key, "\0") === "\0" ? null : $config->getAppValue('mcp', $key);
		}
		$manager = Server::get(ISystemTagManager::class);
		$suffix = bin2hex(random_bytes(4));
		$name = 'mcp-it-tsrch-' . $suffix;
		$this->tags[] = $visible = $manager->createTag($name, true, true);
		$this->tags[] = $invisible = $manager->createTag($name, false, false);
		// Names are unique per visibility and assignability: a public and a restricted tag can share one name.
		$this->tags[] = $manager->createTag($name . '-twin', true, true);
		$this->tags[] = $manager->createTag($name . '-twin', true, false);
		$this->tags[] = $exclusion = $manager->createTag('mcp-it-tsrch-exclusion-' . $suffix, true, true);
		$config->setAppValue('mcp', VisibilityGuard::CONFIG_KEY, json_encode([$exclusion->getId()], JSON_THROW_ON_ERROR));
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true);
		$mapper = Server::get(ISystemTagObjectMapper::class);
		$roots = Server::get(IRootFolder::class);
		$ids = [];
		foreach ([$alice, $admin] as $user) {
			$policy->setEligible($user->getUID(), true); $policy->setConnected($user->getUID(), true);
			$policy->setGrant($user->getUID(), 'files', 'read', true);
			$home = $roots->getUserFolder($user->getUID());
			$assign = [
				'only-visible-' . $suffix . '.txt' => [$visible->getId()],
				'only-invisible-' . $suffix . '.txt' => [$invisible->getId()],
				'both-' . $suffix . '.txt' => [$visible->getId(), $invisible->getId()],
				'excluded-' . $suffix . '.txt' => [$visible->getId(), $exclusion->getId()],
			];
			foreach ($assign as $file => $tagIds) {
				$id = (string)$home->newFile($file, 'x')->getId();
				$mapper->assignTags($id, 'files', $tagIds);
				$ids[] = $id;
			}
			$folder = $home->newFolder('folder-' . $suffix);
			$mapper->assignTags((string)$folder->getId(), 'files', [$visible->getId()]);
			$ids[] = (string)$folder->getId();
		}
		$before = $mapper->getTagIdsForObjects($ids, 'files');

		foreach ([$alice, $admin] as $user) {
			foreach ([LoginFactory::basic($user->getUID()), LoginFactory::bearer($user->getUID())] as $credential) {
				$client = new McpClient($credential);
				[$paths, $text] = $this->search($client, $name);
				sort($paths);
				self::assertSame(['/both-' . $suffix . '.txt', '/folder-' . $suffix, '/only-visible-' . $suffix . '.txt'], $paths, $user->getUID());
				self::assertStringNotContainsString('only-invisible-', $text);
				self::assertStringNotContainsString('excluded-', $text);
				self::assertStringNotContainsString('"' . $invisible->getId() . '"', $text);
				foreach (['nope-' . $suffix, $name . '-twin', 'mcp-it-tsrch-exclusion-' . $suffix] as $refused) {
					$reply = $client->tool('files_search_by_tag', ['tag' => $refused]);
					self::assertFalse($reply->ok(), $refused);
					self::assertSame(ImageSearchMessages::tagNotFound(), $reply->text(), $refused);
				}
			}
		}
		self::assertSame($before, $mapper->getTagIdsForObjects($ids, 'files'), 'searching changed no tag relation');
	}

	/**
	 * Walks the search one native result per page, so a page the post-filter empties is crossed by next_offset.
	 *
	 * @param McpClient $client authenticated MCP client
	 * @param string $name the tag name
	 * @return array{list<string>,string} the paths found and the raw answers
	 */
	private function search(McpClient $client, string $name): array {
		[$paths, $text, $offset, $pages] = [[], '', 0, 0];
		do {
			$page = $client->tool('files_search_by_tag', ['tag' => $name, 'limit' => 1, 'offset' => $offset]);
			self::assertTrue($page->ok(), $page->describe());
			$text .= $page->text();
			$json = $page->json();
			self::assertSame(['tag', 'folder', 'offset', 'limit', 'next_offset', 'files'], array_keys($json));
			self::assertLessThanOrEqual(1, count($json['files']));
			$paths = [...$paths, ...array_column($json['files'], 'path')];
			[$offset, $pages] = [$json['next_offset'], $pages + 1];
			self::assertLessThan(100, $pages, 'the search ends');
		} while ($offset !== null);
		return [$paths, $text];
	}

	/** @param string $prefix disposable user prefix @return IUser a fresh user, removed in tearDown */
	private function user(string $prefix): IUser {
		$user = Server::get(IUserManager::class)->createUser($prefix . bin2hex(random_bytes(4)), bin2hex(random_bytes(24)));
		self::assertInstanceOf(IUser::class, $user);
		return $this->users[] = $user;
	}
}
