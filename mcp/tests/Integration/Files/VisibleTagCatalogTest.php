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
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;

/**
 * Existing NC34/35 cells: files_list_visible_tags over real HTTP (app password and OAuth) pages the native catalog of
 * user-visible tags for a user and for an administrator alike: the invisible tag and the MCP exclusion tag never come
 * out, can_assign is the native answer for each caller, and no tag is created, renamed or deleted by the listing.
 */
final class VisibleTagCatalogTest extends IntegrationTestCase {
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

	/** @return void the visible tags only, with each caller's native can_assign, for a user and an administrator */
	public function testUserAndAdministratorSeeOnlyVisibleTagsWithoutTheExclusionTag(): void {
		$alice = $this->user('mcp-it-vtags-a-');
		$admin = $this->user('mcp-it-vtags-x-');
		Server::get(IGroupManager::class)->get('admin')?->addUser($admin);
		self::assertTrue(Server::get(IGroupManager::class)->isAdmin($admin->getUID()));
		$config = Server::get(IConfig::class);
		$this->saved = [];
		foreach ([GrantPolicy::SERVICE_KEY, VisibilityGuard::CONFIG_KEY] as $key) {
			$this->saved[$key] = $config->getAppValue('mcp', $key, "\0") === "\0" ? null : $config->getAppValue('mcp', $key);
		}
		$manager = Server::get(ISystemTagManager::class);
		$suffix = bin2hex(random_bytes(4));
		$this->tags[] = $public = $manager->createTag('mcp-it-vtag-public-' . $suffix, true, true);
		$this->tags[] = $restricted = $manager->createTag('mcp-it-vtag-restricted-' . $suffix, true, false);
		$this->tags[] = $invisible = $manager->createTag('mcp-it-vtag-invisible-' . $suffix, false, false);
		$this->tags[] = $exclusion = $manager->createTag('mcp-it-vtag-exclusion-' . $suffix, true, true);
		$config->setAppValue('mcp', VisibilityGuard::CONFIG_KEY, json_encode([$exclusion->getId()], JSON_THROW_ON_ERROR));
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true);
		foreach ([$alice, $admin] as $user) {
			$policy->setEligible($user->getUID(), true); $policy->setConnected($user->getUID(), true);
			$policy->setGrant($user->getUID(), 'files', 'read', true);
		}
		$before = array_keys($manager->getAllTags());

		foreach ([$alice, $admin] as $user) {
			foreach ([LoginFactory::basic($user->getUID()), LoginFactory::bearer($user->getUID())] as $credential) {
				$listed = $this->catalog(new McpClient($credential), $suffix);
				$restrictedAssign = $user === $admin;
				self::assertSame([
					['id' => $public->getId(), 'name' => 'mcp-it-vtag-public-' . $suffix, 'user_visible' => true, 'user_assignable' => true, 'can_assign' => true],
					['id' => $restricted->getId(), 'name' => 'mcp-it-vtag-restricted-' . $suffix, 'user_visible' => true, 'user_assignable' => false, 'can_assign' => $restrictedAssign],
				], $listed['tags'], $user->getUID());
				self::assertStringNotContainsString('mcp-it-vtag-invisible-', $listed['text']);
				self::assertStringNotContainsString('mcp-it-vtag-exclusion-', $listed['text']);
				self::assertStringNotContainsString('"' . $invisible->getId() . '"', $listed['text']);
				self::assertStringNotContainsString('"' . $exclusion->getId() . '"', $listed['text']);
			}
		}
		self::assertSame($before, array_keys($manager->getAllTags()), 'listing created or deleted no tag');
	}

	/**
	 * Walks the whole catalog one tag per page, so this test's two visible tags always span several pages.
	 *
	 * @param McpClient $client authenticated MCP client
	 * @param string $suffix suffix of this test's tags
	 * @return array{tags:list<array<string,mixed>>,text:string} this test's tags across every page, and the raw answers
	 */
	private function catalog(McpClient $client, string $suffix): array {
		[$tags, $text, $offset, $pages] = [[], '', 0, 0];
		do {
			$page = $client->tool('files_list_visible_tags', ['limit' => 1, 'offset' => $offset]);
			self::assertTrue($page->ok(), $page->describe());
			$text .= $page->text();
			$json = $page->json();
			self::assertSame(['order', 'offset', 'limit', 'next_offset', 'tags'], array_keys($json));
			self::assertSame([$offset, 1], [$json['offset'], $json['limit']]);
			self::assertCount($json['next_offset'] === null ? count($json['tags']) : 1, $json['tags']);
			self::assertContains($json['next_offset'], [null, $offset + 1]);
			foreach ($json['tags'] as $tag) {
				if (str_ends_with((string)$tag['name'], '-' . $suffix)) {
					$tags[] = $tag;
				}
			}
			[$offset, $pages] = [$json['next_offset'], $pages + 1];
			self::assertLessThan(1000, $pages, 'the catalog ends');
		} while ($offset !== null);
		self::assertGreaterThanOrEqual(2, $pages, 'the visible tags of this test alone take two pages');
		return ['tags' => $tags, 'text' => $text];
	}

	/** @param string $prefix disposable user prefix @return IUser a fresh user, removed in tearDown */
	private function user(string $prefix): IUser {
		$user = Server::get(IUserManager::class)->createUser($prefix . bin2hex(random_bytes(4)), bin2hex(random_bytes(24)));
		self::assertInstanceOf(IUser::class, $user);
		return $this->users[] = $user;
	}
}
