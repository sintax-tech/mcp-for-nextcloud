<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Policy;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\ResourceScope\Groups\GroupScopeActivation;
use OCA\Mcp\Db\{GroupResourceScopeMapper, IdentityKey, PolicyStateMapper, ResourceScopeMapper};
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\{Http, LoginFactory, McpClient};
use OCP\Files\IRootFolder;
use OCP\{IConfig, IGroupManager, IUser, IUserManager, Server};

/** The shipped admin routes, native membership and an existing Bearer apply and undo the same group restriction. */
final class GroupScopePanelTest extends IntegrationTestCase {
	use \OCA\Mcp\Tests\Integration\Support\AdminWebSession;

	/** @var IUser|null Disposable native member. */
	private ?IUser $actor = null;
	/** @var string|null Disposable group, whose GID is intentionally different from the navigation UID. */
	private ?string $gid = null;
	/** @var string|null Original global service setting. */
	private ?string $service = null;

	/** @return void Remove only owned rows, group and account and restore the service setting. */
	protected function tearDown(): void {
		if ($this->gid !== null) {
			Server::get(IGroupManager::class)->get($this->gid)?->delete();
			foreach ([GroupResourceScopeMapper::ITEMS_TABLE, GroupResourceScopeMapper::MODES_TABLE] as $table) {
				$qb = $this->official()->getQueryBuilder();
				$qb->delete($table)->where($qb->expr()->eq('group_key', $qb->createNamedParameter(IdentityKey::group($this->gid))))->executeStatement();
			}
		}
		$this->actor?->delete();
		if ($this->service !== null) {
			$config = Server::get(IConfig::class);
			$this->service === '' ? $config->deleteAppValue('mcp', GrantPolicy::SERVICE_KEY) : $config->setAppValue('mcp', GrantPolicy::SERVICE_KEY, $this->service);
		}
		parent::tearDown();
	}

	/**
	 * @param string $uid Native session owner.
	 * @return list<string> Session cookies, native app-password authorization and CSRF token.
	 */
	private function session(string $uid): array {
		if ($uid === 'admin') {
			return $this->adminSession();
		}
		$auth = 'Authorization: ' . LoginFactory::basic($uid)->authorization();
		$response = Http::request('GET', Http::BASE . '/index.php/csrftoken', [$auth, 'Accept: application/json']);
		preg_match_all('/^Set-Cookie:\s*([^=;\s]+=[^;\r\n]*)/mi', $response['headers'], $cookies);
		return [$auth, 'Cookie: ' . implode('; ', $cookies[1]), 'requesttoken: ' . (json_decode($response['body'], true)['token'] ?? '')];
	}

	/**
	 * @param list<string> $session Real native session headers.
	 * @param string $method HTTP verb.
	 * @param string $path App route and optional query.
	 * @param array<string,mixed>|null $body JSON command, without credentials.
	 * @param int $status Required native HTTP status.
	 * @return array<string,mixed> Decoded JSON response.
	 */
	private function request(array $session, string $method, string $path, ?array $body = null, int $status = 200): array {
		$response = Http::request($method, Http::BASE . '/index.php/apps/mcp' . $path,
			[...$session, 'Accept: application/json', 'Content-Type: application/json'], $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR));
		self::assertSame($status, $response['status'], $response['body']);
		return json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
	}

	/** @return void Preview is effect-free, confirm narrows tools without sharing, undo restores, and context is fresh. */
	public function testAdminGroupFlowUsesTheShippedBarrierAndRealPolicyCommands(): void {
		self::assertSame(['files' => true, 'calendar' => true, 'tasks' => true, 'deck' => true], GroupScopeActivation::MODULES);
		$suffix = bin2hex(random_bytes(5));
		$this->actor = Server::get(IUserManager::class)->createUser('mcp-it-gs2-member-' . $suffix, bin2hex(random_bytes(24)));
		self::assertInstanceOf(IUser::class, $this->actor);
		$uid = $this->actor->getUID();
		$this->gid = 'mcp-it-gs2-group-' . $suffix;
		$group = Server::get(IGroupManager::class)->createGroup($this->gid);
		self::assertNotNull($group);
		$group->addUser($this->actor);
		$this->service = Server::get(IConfig::class)->getAppValue('mcp', GrantPolicy::SERVICE_KEY, '');
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true);
		$policy->setEligible($uid, true);
		$policy->setConnected($uid, true);
		$home = Server::get(IRootFolder::class)->getUserFolder($uid);
		$folder = $home->newFolder('Selected');
		$folder->newFile('allowed.txt', 'allowed');
		$home->newFile('outside.txt', 'outside');
		$client = new McpClient(LoginFactory::bearer($uid));
		self::assertTrue($client->tool('files_read', ['path' => '/outside.txt'])->ok());
		$admin = $this->session('admin');
		$member = $this->session($uid);
		$base = '/api/group-scope';
		$groupQuery = '?groupId=' . rawurlencode($this->gid);
		$query = $groupQuery . '&memberUid=' . rawurlencode($uid);
		$summary = $this->request($admin, 'GET', $base . $groupQuery);
		foreach ($summary['rows'] as $row) {
			self::assertSame(in_array($row['module'], ['files', 'calendar', 'tasks', 'deck'], true), $row['active'], $row['module']);
		}
		$shown = $this->request($admin, 'GET', $base . '/files' . $query);
		self::assertSame($this->gid, $shown['groupId']);
		$draft = ['groupId' => $this->gid, 'expectedRevision' => $shown['revision'], 'mode' => 'restricted', 'items' => [(string)$folder->getId()], 'memberUid' => $uid];
		$preview = $this->request($admin, 'POST', $base . '/files/preview', $draft);
		self::assertSame(1, $preview['proposed']['count']);
		self::assertSame($shown['revision'], Server::get(PolicyStateMapper::class)->state()['revision']);
		self::assertNull(Server::get(GroupResourceScopeMapper::class)->forModule($this->gid, 'files'));
		self::assertTrue($client->tool('files_read', ['path' => '/outside.txt'])->ok());
		$saved = $this->request($admin, 'PUT', $base . '/files', $draft);
		self::assertTrue($saved['changed']);
		self::assertTrue($client->tool('files_read', ['path' => '/Selected/allowed.txt'])->ok());
		self::assertFalse($client->tool('files_read', ['path' => '/outside.txt'])->ok());
		self::assertNull(Server::get(ResourceScopeMapper::class)->forModule($uid, 'files'));
		$this->request($admin, 'PUT', $base . '/files', $draft, 409);
		$this->request($admin, 'POST', '/api/grants/undo', ['expectedRevision' => $saved['revision'], 'receiptId' => $saved['receiptId']]);
		self::assertTrue($client->tool('files_read', ['path' => '/outside.txt'])->ok());
		foreach ([['GET', $base . $groupQuery], ['GET', $base . '/files' . $query], ['GET', $base . '/files/candidates' . $query],
			['POST', $base . '/files/preview'], ['PUT', $base . '/files']] as [$method, $path]) {
			$this->request($member, $method, $path, in_array($method, ['POST', 'PUT'], true) ? $draft : null, 403);
		}
		$group->removeUser($this->actor);
		$this->request($admin, 'GET', $base . '/files/candidates' . $query, null, 400);
		$draft['expectedRevision'] = Server::get(PolicyStateMapper::class)->state()['revision'];
		$this->request($admin, 'PUT', $base . '/files', $draft, 400);
		// Orphan rules remain visible without a member and can be removed and undone through real routes.
		$group->addUser($this->actor);
		$draft['expectedRevision'] = Server::get(PolicyStateMapper::class)->state()['revision'];
		$this->request($admin, 'PUT', $base . '/files', $draft);
		$group->delete();
		$orphans = $this->request($admin, 'GET', '/api/group-scope-orphans?page=1');
		$ours = array_values(array_filter($orphans['items'], fn (array $row): bool => $row['groupId'] === $this->gid));
		self::assertCount(1, $ours);
		self::assertSame(['groupId', 'module', 'count'], array_keys($ours[0]));
		$remove = ['groupId' => $this->gid, 'module' => 'files', 'expectedRevision' => $orphans['revision']];
		$recreated = Server::get(IGroupManager::class)->createGroup($this->gid);
		self::assertNotNull($recreated);
		$this->request($admin, 'DELETE', '/api/group-scope-orphans', $remove, 400);
		$recreated->delete();
		$removed = $this->request($admin, 'DELETE', '/api/group-scope-orphans', $remove);
		self::assertNull(Server::get(GroupResourceScopeMapper::class)->forModule($this->gid, 'files'));
		$this->request($admin, 'POST', '/api/grants/undo', ['expectedRevision' => $removed['revision'], 'receiptId' => $removed['receiptId']]);
		self::assertNotNull(Server::get(GroupResourceScopeMapper::class)->forModule($this->gid, 'files'));
		$this->request($member, 'GET', '/api/group-scope-orphans', null, 403);
		$this->request($member, 'DELETE', '/api/group-scope-orphans', $remove, 403);
	}
}
