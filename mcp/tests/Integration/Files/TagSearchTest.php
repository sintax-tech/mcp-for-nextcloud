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
use OCP\IDBConnection;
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
		// createTag refuses a name already taken in both pins, but older instances still hold homonyms: they are set
		// up the way that data sits in the table, then read back through the native manager.
		$this->tags[] = $invisible = $this->legacyTag($name, false, false);
		$this->tags[] = $manager->createTag($name . '-twin', true, true);
		$this->tags[] = $this->legacyTag($name . '-twin', true, false);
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
			$child = $folder->newFile('child-' . $suffix . '.txt', 'x');
			foreach ([$folder, $child] as $tagged) {
				$mapper->assignTags((string)$tagged->getId(), 'files', [$visible->getId()]);
				$ids[] = (string)$tagged->getId();
			}
		}
		$before = $mapper->getTagIdsForObjects($ids, 'files');

		foreach ([$alice, $admin] as $user) {
			foreach ([LoginFactory::basic($user->getUID()), LoginFactory::bearer($user->getUID())] as $credential) {
				$client = new McpClient($credential);
				[$paths, $text] = $this->search($client, $name);
				self::assertSame(count($paths), count(array_unique($paths)), 'each file once, also the one in several native rows');
				sort($paths);
				self::assertSame(['/both-' . $suffix . '.txt', '/folder-' . $suffix, '/folder-' . $suffix . '/child-' . $suffix . '.txt',
					'/only-visible-' . $suffix . '.txt'], $paths, $user->getUID());
				// The searched folder carries the tag itself: a window of one still reaches its child.
				[$inside] = $this->search($client, $name, '/folder-' . $suffix);
				self::assertSame(['/folder-' . $suffix . '/child-' . $suffix . '.txt'], $inside);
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
	 * Walks the search one native row per page, so a page the post-filter empties is crossed by next_cursor.
	 *
	 * @param McpClient $client authenticated MCP client
	 * @param string $name the tag name
	 * @param string|null $folder folder to search in, the whole of the user's files when null
	 * @return array{list<string>,string} the paths found and the raw answers
	 */
	private function search(McpClient $client, string $name, ?string $folder = null): array {
		[$paths, $text, $cursor, $pages] = [[], '', null, 0];
		do {
			$page = $client->tool('files_search_by_tag', ['tag' => $name, 'limit' => 1] + ($folder === null ? [] : ['folder' => $folder])
				+ ($cursor === null ? [] : ['cursor' => $cursor]));
			self::assertTrue($page->ok(), $page->describe());
			$text .= $page->text();
			$json = $page->json();
			self::assertSame(['tag', 'folder', 'limit', 'next_cursor', 'files'], array_keys($json));
			self::assertLessThanOrEqual(1, count($json['files']));
			$paths = [...$paths, ...array_column($json['files'], 'path')];
			[$cursor, $pages] = [$json['next_cursor'], $pages + 1];
			self::assertLessThan(100, $pages, 'the search ends');
		} while ($cursor !== null);
		return [$paths, $text];
	}

	/**
	 * @param string $name tag name another tag already has
	 * @param bool $visible user visibility
	 * @param bool $assignable user assignability
	 * @return ISystemTag the tag, inserted as older Nextcloud versions let it be and read back natively
	 */
	private function legacyTag(string $name, bool $visible, bool $assignable): ISystemTag {
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->insert('systemtag')->values([
			'name' => $query->createNamedParameter($name),
			'visibility' => $query->createNamedParameter($visible ? 1 : 0),
			'editable' => $query->createNamedParameter($assignable ? 1 : 0),
			'etag' => $query->createNamedParameter(md5($name . (int)$visible . (int)$assignable)),
		])->executeStatement();
		$tags = Server::get(ISystemTagManager::class)->getTagsByIds([(string)$query->getLastInsertId()]);
		return reset($tags) ?: throw new \RuntimeException('Legacy tag not inserted');
	}

	/** @param string $prefix disposable user prefix @return IUser a fresh user, removed in tearDown */
	private function user(string $prefix): IUser {
		$user = Server::get(IUserManager::class)->createUser($prefix . bin2hex(random_bytes(4)), bin2hex(random_bytes(24)));
		self::assertInstanceOf(IUser::class, $user);
		return $this->users[] = $user;
	}
}
