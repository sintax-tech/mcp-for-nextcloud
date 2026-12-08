<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Policy;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\Access\ResourceScope\Groups\{GroupScopeActivation, GroupScopeSource, GroupScopeWriter};
use OCA\Mcp\Db\{GroupResourceScopeMapper, IdentityKey, PolicyStateMapper};
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\{LoginFactory, McpClient};
use OCP\Files\IRootFolder;
use OCP\{IConfig, IGroupManager, IUser, IUserManager, Server};

/** An already-issued Bearer observes native group changes and intersected roots on both fixed server pins. */
final class GroupScopeResolutionTest extends IntegrationTestCase {
	private ?IUser $actor = null;
	/** @var list<string> Disposable native GIDs; no production group is touched. */
	private array $gids = [];
	private ?string $service = null;

	/** @return void Delete only owned group rows/accounts and restore the global service setting. */
	protected function tearDown(): void {
		$db = $this->official();
		$groups = Server::get(IGroupManager::class);
		foreach ($this->gids as $gid) {
			$groups->get($gid)?->delete();
			foreach ([GroupResourceScopeMapper::ITEMS_TABLE, GroupResourceScopeMapper::MODES_TABLE] as $table) {
				$qb = $db->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('group_key', $qb->createNamedParameter(IdentityKey::group($gid))))->executeStatement();
			}
		}
		$this->actor?->delete();
		if ($this->service !== null) {
			$config = Server::get(IConfig::class);
			$this->service === '' ? $config->deleteAppValue('mcp', GrantPolicy::SERVICE_KEY) : $config->setAppValue('mcp', GrantPolicy::SERVICE_KEY, $this->service);
		}
		parent::tearDown();
	}

	/** @return void Native member add/remove, rename and same-GID recreation narrow an existing Bearer. */
	public function testExistingBearerUsesFreshGroupMembershipAndRevisionSnapshots(): void {
		$suffix = bin2hex(random_bytes(5));
		$this->actor = Server::get(IUserManager::class)->createUser('mcp-it-gs1-' . $suffix, bin2hex(random_bytes(24)));
		self::assertInstanceOf(IUser::class, $this->actor);
		$uid = $this->actor->getUID();
		$config = Server::get(IConfig::class);
		$this->service = $config->getAppValue('mcp', GrantPolicy::SERVICE_KEY, '');
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true); $policy->setEligible($uid, true); $policy->setConnected($uid, true);
		$root = Server::get(IRootFolder::class)->getUserFolder($uid);
		$outer = $root->newFolder('Outer'); $nested = $outer->newFolder('Nested');
		$nested->newFile('allowed.txt', 'allowed');
		$outer->newFile('outside.txt', 'outside');
		$root->newFile('unrestricted.txt', 'unrestricted');
		$manager = Server::get(IGroupManager::class);
		$this->gids = ['mcp-it-gs1-outer-' . $suffix, 'mcp-it-gs1-inner-' . $suffix];
		$one = $manager->createGroup($this->gids[0]); $two = $manager->createGroup($this->gids[1]);
		self::assertNotNull($one); self::assertNotNull($two);
		$one->addUser($this->actor); $two->addUser($this->actor);
		$client = new McpClient(LoginFactory::bearer($uid));
		self::assertTrue($client->tool('files_read', ['path' => '/unrestricted.txt'])->ok());
		// Only this test injects activation while the production barrier awaits the complete GS-1 proof.
		$commands = new GroupScopeWriter(Server::get(PolicyWriter::class), Server::get(GroupResourceScopeMapper::class),
			new GroupScopeSource($manager), new GroupScopeActivation(['files' => true]));
		$save = static function (string $gid, ?array $items) use ($commands): void {
			$commands->setGroupResourceScope(Server::get(PolicyStateMapper::class)->state()['revision'], 'admin', $gid, 'files', $items);
		};
		$save($this->gids[0], [(string)$outer->getId()]);
		$save($this->gids[1], [(string)$nested->getId()]);
		self::assertTrue($client->tool('files_read', ['path' => '/Outer/Nested/allowed.txt'])->ok());
		self::assertSame(['/Outer/Nested'], array_column($client->tool('files_list', ['path' => '/'])->json(), 'path'));
		$refused = $client->tool('files_read', ['path' => '/Outer/outside.txt']);
		self::assertTrue($refused->isError());
		self::assertSame($client->tool('files_read', ['path' => '/Outer/missing.txt'])->fingerprint(), $refused->fingerprint());
		self::assertTrue($two->setDisplayName('Renamed display label'));
		self::assertTrue($client->tool('files_read', ['path' => '/Outer/outside.txt'])->isError());
		$two->removeUser($this->actor);
		self::assertTrue($client->tool('files_read', ['path' => '/Outer/outside.txt'])->ok());
		self::assertTrue($client->tool('files_read', ['path' => '/unrestricted.txt'])->isError());
		$two->addUser($this->actor);
		self::assertTrue($client->tool('files_read', ['path' => '/Outer/outside.txt'])->isError());
		self::assertTrue($two->delete());
		self::assertTrue($client->tool('files_read', ['path' => '/Outer/outside.txt'])->ok());
		$two = $manager->createGroup($this->gids[1]); self::assertNotNull($two); $two->addUser($this->actor);
		self::assertTrue($client->tool('files_read', ['path' => '/Outer/outside.txt'])->isError());
		$save($this->gids[0], []);
		self::assertTrue($client->tool('files_read', ['path' => '/Outer/Nested/allowed.txt'])->isError());
		self::assertSame([], $client->tool('files_list', ['path' => '/'])->json());
		self::assertSame(200, $client->listStatus(), 'the original token remains valid; scopes only narrow resources');
	}
}
