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

/**
 * Existing NC34/35 cells: files_list_favorites over real HTTP (app password and OAuth) lists the caller's own native
 * favorites only (not the favorites of the owner of a file shared with them), leaves out a favorite hidden by an MCP
 * exclusion tag without counting it, and files_list reports the same favorite state per entry. Nothing changes.
 */
final class FavoritesListTest extends IntegrationTestCase {
	/** @var list<IUser> owned disposable accounts */
	private array $users = [];
	/** @var list<ISystemTag> owned tags */
	private array $tags = [];
	/** @var list<IShare> owned shares */
	private array $shares = [];
	/** Previous MCP global switch and exclusion selection, restored after the test; null when untouched. */
	private ?array $saved = null;

	/** @return void restore the switch and the exclusion selection, then remove owned shares, tags and accounts */
	protected function tearDown(): void {
		foreach ($this->shares as $share) {
			Server::get(IShareManager::class)->deleteShare($share);
		}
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

	/** @return void only alice's own reachable favorites, the same state in files_list, nothing changed */
	public function testListsOnlyTheCallersOwnReachableFavorites(): void {
		$alice = $this->user('mcp-it-fav-a-');
		$bob = $this->user('mcp-it-fav-b-');
		$config = Server::get(IConfig::class);
		$this->saved = [];
		foreach ([GrantPolicy::SERVICE_KEY, VisibilityGuard::CONFIG_KEY] as $key) {
			$this->saved[$key] = $config->getAppValue('mcp', $key, "\0") === "\0" ? null : $config->getAppValue('mcp', $key);
		}
		$suffix = bin2hex(random_bytes(4));
		$this->tags[] = $exclusion = Server::get(ISystemTagManager::class)->createTag('mcp-it-fav-exclusion-' . $suffix, true, true);
		$config->setAppValue('mcp', VisibilityGuard::CONFIG_KEY, json_encode([$exclusion->getId()], JSON_THROW_ON_ERROR));
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true); $policy->setEligible($alice->getUID(), true); $policy->setConnected($alice->getUID(), true);
		$policy->setGrant($alice->getUID(), 'files', 'read', true);

		$roots = Server::get(IRootFolder::class);
		$home = $roots->getUserFolder($alice->getUID());
		$liked = $home->newFile('liked-' . $suffix . '.txt', 'x');
		$home->newFile('plain-' . $suffix . '.txt', 'x');
		$folder = $home->newFolder('folder-' . $suffix);
		$hidden = $home->newFile('excluded-' . $suffix . '.txt', 'x');
		Server::get(ISystemTagObjectMapper::class)->assignTags((string)$hidden->getId(), 'files', [$exclusion->getId()]);
		$bobs = $roots->getUserFolder($bob->getUID())->newFile('bobs-' . $suffix . '.txt', 'x');
		$share = Server::get(IShareManager::class)->newShare();
		$share->setNode($bobs)->setShareType(IShare::TYPE_USER)->setSharedWith($alice->getUID())->setSharedBy($bob->getUID())
			->setPermissions(\OCP\Constants::PERMISSION_READ);
		$this->shares[] = Server::get(IShareManager::class)->createShare($share);

		$favorites = Server::get(ITagManager::class);
		$aliceTags = $favorites->load('files', [], false, $alice->getUID());
		$bobTags = $favorites->load('files', [], false, $bob->getUID());
		foreach ([$liked, $folder, $hidden] as $node) {
			self::assertTrue($aliceTags->addToFavorites($node->getId()));
		}
		self::assertTrue($bobTags->addToFavorites($bobs->getId()), 'the owner of the share has it as a favorite, alice does not');
		$before = [$aliceTags->getFavorites(), $bobTags->getFavorites()];

		foreach ([LoginFactory::basic($alice->getUID()), LoginFactory::bearer($alice->getUID())] as $credential) {
			$client = new McpClient($credential);
			[$paths, $text] = $this->favorites($client);
			sort($paths);
			self::assertSame(['/folder-' . $suffix, '/liked-' . $suffix . '.txt'], $paths);
			self::assertStringNotContainsString('excluded-', $text);
			self::assertStringNotContainsString('bobs-', $text);

			$listed = $client->tool('files_list', ['path' => '/']);
			self::assertTrue($listed->ok(), $listed->describe());
			$state = array_column($listed->json(), 'favorite', 'path');
			$expected = ['/bobs-' . $suffix . '.txt' => false, '/folder-' . $suffix => true, '/liked-' . $suffix . '.txt' => true,
				'/plain-' . $suffix . '.txt' => false];
			$found = array_intersect_key($state, $expected);
			ksort($expected);
			ksort($found);
			self::assertSame($expected, $found, 'the file bob shared is not alice\'s favorite; ' . ($expected === $found ? '' : FavoriteShareDiagnostics::describe($this->shares[0]->getFullId(), $bob->getUID(), $alice->getUID(), $bobs->getName())));
		}
		self::assertSame($before, [$favorites->load('files', [], false, $alice->getUID())->getFavorites(),
			$favorites->load('files', [], false, $bob->getUID())->getFavorites()], 'listing changed no favorite');
	}

	/**
	 * Walks the favorites one per page.
	 *
	 * @param McpClient $client authenticated MCP client
	 * @return array{list<string>,string} the listed paths and the raw answers
	 */
	private function favorites(McpClient $client): array {
		[$paths, $text, $offset, $pages] = [[], '', 0, 0];
		do {
			$page = $client->tool('files_list_favorites', ['limit' => 1, 'offset' => $offset]);
			self::assertTrue($page->ok(), $page->describe());
			$text .= $page->text();
			$json = $page->json();
			self::assertSame(['offset', 'limit', 'next_offset', 'files'], array_keys($json));
			self::assertSame([true], array_values(array_unique(array_column($json['files'], 'favorite') ?: [true])));
			$paths = [...$paths, ...array_column($json['files'], 'path')];
			[$offset, $pages] = [$json['next_offset'], $pages + 1];
			self::assertLessThan(20, $pages, 'the list ends');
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
