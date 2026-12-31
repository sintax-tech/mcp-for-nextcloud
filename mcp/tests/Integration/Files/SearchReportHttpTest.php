<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Files;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCA\Mcp\Modules\Files\Presentation\SearchMessages;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
use OCA\Mcp\Tests\Integration\Support\McpClient;
use OCP\Constants;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use OCP\Share\IManager;
use OCP\Share\IShare;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;

/**
 * files_search over real HTTP (app password and OAuth) and the native name search: the report of every answer, folder
 * and match, disjoint pages, received shares, excluded files that change neither the results nor a count, and a content
 * request on a server without the full-text search apps, which is an error and never a list of names (#91).
 */
final class SearchReportHttpTest extends IntegrationTestCase {
	/** Matching files of the folder, more than the first window of rows of a one-entry page. */
	private const FILES = 24;
	/** @var list<IUser> owned disposable accounts */
	private array $users = [];
	/** Owned exclusion tag. */
	private ?ISystemTag $tag = null;
	/** @var array<string, string|null> previous MCP switch and exclusion selection */
	private array $saved = [];
	/** Random part of every name. */
	private string $id = '';
	/** Files root of the actor. */
	private Folder $home;

	/** @return void One actor with files.read, a folder of matching files and one received share. */
	protected function setUp(): void {
		parent::setUp();
		$config = Server::get(IConfig::class);
		foreach ([GrantPolicy::SERVICE_KEY, VisibilityGuard::CONFIG_KEY] as $key) {
			$this->saved[$key] = $config->getAppValue('mcp', $key, "\0") === "\0" ? null : $config->getAppValue('mcp', $key);
		}
		$config->deleteAppValue('mcp', VisibilityGuard::CONFIG_KEY);
		$this->id = bin2hex(random_bytes(4));
		[$owner, $actor] = [$this->user('mcp-it-srch-o-'), $this->user('mcp-it-srch-a-')];
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true);
		$policy->setEligible($actor->getUID(), true);
		$policy->setConnected($actor->getUID(), true);
		$policy->setGrant($actor->getUID(), 'files', 'read', true);
		$root = Server::get(IRootFolder::class);
		$shared = $root->getUserFolder($owner->getUID())->newFolder('Received-' . $this->id);
		$shared->newFile("s_{$this->id} shared.txt", 'x');
		$shares = Server::get(IManager::class);
		$share = $shares->createShare($shares->newShare()->setNode($shared)->setShareType(IShare::TYPE_USER)->setSharedBy($owner->getUID())
			->setSharedWith($actor->getUID())->setPermissions(Constants::PERMISSION_READ));
		$shares->acceptShare($share, $actor->getUID());
		$this->home = $root->getUserFolder($actor->getUID());
		$folder = $this->home->newFolder('Many-' . $this->id);
		for ($i = 0; $i < self::FILES; $i++) {
			$folder->newFile("s_{$this->id} $i.txt", 'x');
		}
		$this->home->newFile("S_{$this->id}", 'x');
		$this->home->newFile("a s_{$this->id}.txt", 'x');
		// The underscore of the query is literal: this name must never match.
		$this->home->newFile("sx{$this->id}.txt", 'x');
	}

	/** @return void Restore the settings, then remove the owned tag and accounts. */
	protected function tearDown(): void {
		$config = Server::get(IConfig::class);
		foreach ($this->saved as $key => $value) {
			$value === null ? $config->deleteAppValue('mcp', $key) : $config->setAppValue('mcp', $key, $value);
		}
		if ($this->tag !== null) {
			Server::get(ISystemTagManager::class)->deleteTags([$this->tag->getId()]);
		}
		foreach ($this->users as $user) {
			$user->delete();
		}
		parent::tearDown();
	}

	/** @return void The match, the folder and the pages over the native search, with both credentials. */
	public function testNameSearchReportsMatchesFoldersAndPages(): void {
		$many = "/Many-{$this->id}";
		foreach ($this->clients() as $client) {
			$query = 's_' . $this->id;
			[$all, $pages] = $this->walk($client, ['query' => $query]);
			self::assertCount(self::FILES + 3, $all);
			self::assertContains("/Received-{$this->id}/s_{$this->id} shared.txt", $all, 'received shares are searched');
			self::assertNotContains("/sx{$this->id}.txt", $all);
			self::assertCount(self::FILES + 3, $pages, 'one entry a page, and no empty last page');
			self::assertSame(['name', 'substring', ['path' => '/', 'shares_included' => true], 2, 1, false],
				[$pages[0]['searched_on'], $pages[0]['match'], $pages[0]['searched_scope'], $pages[0]['inspected'], $pages[0]['returned'], $pages[0]['truncated']]);
			[$whole] = $this->walk($client, ['query' => $query, 'limit' => 100]);
			self::assertSame($all, $whole, 'the page size changes neither the results nor their order');

			self::assertSame(["/S_{$this->id}"], $this->walk($client, ['query' => $query, 'match' => 'exact'])[0]);
			self::assertCount(self::FILES + 2, $this->walk($client, ['query' => $query, 'match' => 'prefix', 'limit' => 7])[0]);
			[$inside, $pages] = $this->walk($client, ['query' => $query, 'path' => $many, 'limit' => 7]);
			self::assertCount(self::FILES, $inside);
			self::assertSame([], array_filter($inside, static fn (string $path): bool => !str_starts_with($path, $many . '/')));
			self::assertSame($many, $pages[0]['searched_scope']['path']);

			$foreign = $client->tool('files_search', ['query' => $query, 'cursor' => $pages[0]['next_cursor']]);
			self::assertTrue($foreign->isError());
			self::assertSame(['invalid_cursor', SearchMessages::invalidCursor(), 'none'], [$foreign->json()['status'], $foreign->json()['message'], $foreign->json()['searched_on']]);
		}
	}

	/** @return void Without the full-text search apps a content request is an error, and the automatic mode says it used names. */
	public function testAContentRequestNeverAnswersWithNames(): void {
		foreach ($this->clients() as $client) {
			$refused = $client->tool('files_search', ['query' => 's_' . $this->id, 'mode' => 'content']);
			self::assertTrue($refused->isError());
			$report = json_decode($refused->text(), true, 512, JSON_THROW_ON_ERROR);
			self::assertSame(['full_text_search_unavailable', false, 'none', 0, 0, false, null, []], [$report['status'], $report['full_text_active'],
				$report['searched_on'], $report['inspected'], $report['returned'], $report['truncated'], $report['next_cursor'], $report['files']]);
			self::assertStringNotContainsString('.txt', $refused->text());
			$auto = $client->tool('files_search', ['query' => 's_' . $this->id])->json();
			self::assertSame(['name', false, SearchMessages::nameOnlyNotice()], [$auto['searched_on'], $auto['full_text_active'], $auto['notice']]);
		}
	}

	/** @return void An excluded folder answers like a missing one, and what is in it is neither found nor counted. */
	public function testExcludedFilesAreNeitherFoundNorCounted(): void {
		$tags = Server::get(ISystemTagManager::class);
		$this->tag = $tags->createTag('mcp-it-srch-' . $this->id, false, false);
		Server::get(ISystemTagObjectMapper::class)->assignTags((string)$this->home->get("Many-{$this->id}")->getId(), 'files', [$this->tag->getId()]);
		Server::get(IConfig::class)->setAppValue('mcp', VisibilityGuard::CONFIG_KEY, json_encode([$this->tag->getId()], JSON_THROW_ON_ERROR));
		foreach ($this->clients() as $client) {
			$hidden = $client->tool('files_search', ['query' => 's_' . $this->id . ' 1', 'mode' => 'name']);
			$absent = $client->tool('files_search', ['query' => 'absent_' . $this->id, 'mode' => 'name']);
			self::assertSame($absent->text(), $hidden->text(), 'only excluded matches answer like no match');
			[$found, $pages] = $this->walk($client, ['query' => 's_' . $this->id, 'limit' => 3]);
			self::assertCount(3, $found);
			self::assertSame([3, 3, false, null], [$pages[0]['inspected'], $pages[0]['returned'], $pages[0]['truncated'], $pages[0]['next_cursor']],
				'a full page followed only by excluded files is the last one');
			$refusals = [];
			foreach (["/Many-{$this->id}", "/Missing-{$this->id}"] as $path) {
				$reply = $client->tool('files_search', ['query' => 's_' . $this->id, 'path' => $path]);
				self::assertTrue($reply->isError());
				$report = $reply->json();
				self::assertSame($path, $report['searched_scope']['path']);
				unset($report['searched_scope']['path']);
				$refusals[] = $report;
			}
			self::assertSame($refusals[0], $refusals[1]);
			self::assertSame(['folder_unavailable', CommonMessages::notFound(), 'none'], [$refusals[0]['status'], $refusals[0]['message'], $refusals[0]['searched_on']]);
		}
	}

	/** @return list<McpClient> the actor over an app password and over OAuth */
	private function clients(): array {
		$uid = $this->users[1]->getUID();
		return [new McpClient(LoginFactory::basic($uid)), new McpClient(LoginFactory::bearer($uid))];
	}

	/**
	 * @param McpClient $client authenticated client
	 * @param array<string, mixed> $arguments the search by name, one entry a page unless it says otherwise
	 * @return array{list<string>, list<array<string, mixed>>} the paths in order, each one once, and the pages
	 */
	private function walk(McpClient $client, array $arguments): array {
		[$paths, $pages] = [[], []];
		do {
			$reply = $client->tool('files_search', $arguments + ['mode' => 'name', 'limit' => 1]);
			self::assertTrue($reply->ok(), $reply->describe());
			$pages[] = $page = $reply->json();
			array_push($paths, ...array_column($page['files'], 'path'));
			$arguments['cursor'] = $page['next_cursor'];
			self::assertLessThan(100, count($pages), 'the search ends');
		} while ($page['next_cursor'] !== null);
		self::assertSame($paths, array_values(array_unique($paths)), 'no file comes twice');
		return [$paths, $pages];
	}

	/** @param string $prefix disposable user prefix @return IUser a fresh user, removed in tearDown */
	private function user(string $prefix): IUser {
		$user = Server::get(IUserManager::class)->createUser($prefix . bin2hex(random_bytes(4)), bin2hex(random_bytes(24)));
		self::assertInstanceOf(IUser::class, $user);
		return $this->users[] = $user;
	}
}
