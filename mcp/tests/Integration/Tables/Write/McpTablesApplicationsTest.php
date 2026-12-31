<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Tables\Write;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Tables\Integration\ApplicationApi;
use OCA\Mcp\Modules\Tables\Presentation\ApplicationSchema;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\{Credential, Http, LoginFactory, McpClient};
use OCA\Tables\Db\{TableMapper, ViewMapper};
use OCA\Tables\Service\ContextService;
use OCP\App\IAppManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** Two real actors, a native context share and OAuth write/review through the MCP endpoint. */
#[Group('tables')]
final class McpTablesApplicationsTest extends IntegrationTestCase {
	/** @var array<string,Credential> Native session credentials. */
	private array $native = [];
	/** @var list<array{string,string}> Owner and cleanup paths. */
	private array $cleanup = [];

	/** @return void Exercise all five catalog tools and independently check the actual audience and start-page order. */
	public function testAnApplicationGivesAndRemovesAccessWithoutChangingOrderOnRename(): void {
		if (getenv('MCP_IT_WITH_TABLES') !== '1' || Server::get(IAppManager::class)->getAppVersion('tables') !== ApplicationApi::VERSION) {
			$this->markTestSkipped('Requires the pinned Tables 2.5.0 cell.');
		}
		$ownerId = WriteCellScene::OWNER;
		$readerId = WriteCellScene::VIEWER;
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true);
		foreach ([$ownerId, $readerId] as $uid) {
			$policy->setEligible($uid, true);
			$policy->setConnected($uid, true);
			$policy->setGrant($uid, 'tables', 'apps', true);
			$policy->setGrant($uid, 'tables', 'read', true);
		}
		$owner = new McpClient(LoginFactory::bearer($ownerId));
		$reader = new McpClient(LoginFactory::bearer($readerId));
		$table = $this->table('TB-49f first', $ownerId);
		$second = $this->table('TB-49f second', $ownerId);
		$foreign = $this->table('TB-49f private', $readerId);

		$created = $this->confirm($owner, ApplicationSchema::CREATE, ['name' => 'TB-49f planning', 'items' => [['type' => 'table', 'id' => $table]]]);
		self::assertSame('applied', $created['status']);
		$id = $created['application']['id'];
		$this->cleanup[] = [$ownerId, '/ocs/v2.php/apps/tables/api/2/contexts/' . $id];
		$identity = ['application_id' => $id];
		self::assertFalse($reader->tool(ApplicationSchema::READ, $identity)->ok());
		self::assertFalse($reader->tool('tables_list_rows', ['table_id' => $second])->ok());

		$this->request($ownerId, 'POST', '/index.php/apps/tables/api/1/shares',
			['nodeId' => $id, 'nodeType' => 'context', 'receiver' => $readerId, 'receiverType' => 'user']);
		$listing = $reader->tool(ApplicationSchema::LIST, []);
		self::assertTrue($listing->ok(), $listing->describe());
		self::assertContains($id, array_column($listing->json()['applications'], 'id'));
		$read = $reader->tool(ApplicationSchema::READ, $identity);
		self::assertTrue($read->ok(), $read->describe());
		self::assertSame([$table], array_column($read->json()['application']['items'], 'id'));
		self::assertArrayNotHasKey('audience', $read->json()['application']);

		$denied = $reader->tool(ApplicationSchema::UPDATE, $identity + ['name' => 'Unauthorized']);
		self::assertFalse($denied->ok(), $denied->describe());
		$before = $this->context($ownerId, $id);
		$denied = $owner->tool(ApplicationSchema::ITEMS, $identity + ['changes' => [['action' => 'add', 'type' => 'table', 'id' => $foreign]]]);
		self::assertFalse($denied->ok(), $denied->describe());
		self::assertSame($before, $this->context($ownerId, $id));

		$add = $identity + ['changes' => [['action' => 'add', 'type' => 'table', 'id' => $second]]];
		$plan = $this->plan($owner, ApplicationSchema::ITEMS, $add);
		self::assertSame([$readerId], array_column($plan['audience']['recipients'], 'id'));
		self::assertSame('TB-49f planning', $plan['target']['title']);
		self::assertSame('TB-49f second', $plan['added'][0]['title']);
		$shared = $owner->tool(ApplicationSchema::ITEMS, $add + ['confirm' => true, 'plan_state' => $plan['plan_state']]);
		self::assertSame('shared', $shared->json()['scope']);
		self::assertFalse($reader->tool('tables_list_rows', ['table_id' => $second])->ok());
		self::assertSame('applied', $this->confirm($owner, ApplicationSchema::ITEMS, $add)['status']);
		self::assertTrue($reader->tool('tables_list_rows', ['table_id' => $second])->ok());

		$before = $this->context($ownerId, $id);
		$receipt = $this->confirm($owner, ApplicationSchema::UPDATE, $identity + ['name' => 'TB-49f renamed']);
		self::assertSame([$table, $second], array_column($receipt['application']['items'], 'id'));
		$after = $this->context($ownerId, $id);
		self::assertSame('TB-49f renamed', $after['name']);
		self::assertSame([$before['nodes'], $before['pages']], [$after['nodes'], $after['pages']]);

		$remove = $identity + ['changes' => [['action' => 'remove', 'type' => 'table', 'id' => $second]]];
		self::assertSame('applied', $this->confirm($owner, ApplicationSchema::ITEMS, $remove)['status']);
		self::assertFalse($reader->tool('tables_list_rows', ['table_id' => $second])->ok());
		self::assertTrue($owner->tool('tables_list_rows', ['table_id' => $second])->ok(), 'Only membership in the application was removed');
		$this->checkNativeImport($owner, $ownerId, $id, $table, $second, orphan: false);
		$this->checkNativeImport($owner, $ownerId, $id, $this->tableWithoutMatchingView($ownerId), $second, orphan: true);
	}

	/**
	 * @param McpClient $owner Authenticated context owner.
	 * @param string $uid Native owner.
	 * @param int $healthy ID of the unaffected application.
	 * @param int $table Destination table.
	 * @param int $second Original ID of the second exported item.
	 * @param bool $orphan Whether the import should produce a view with no corresponding row.
	 * @return void
	 */
	private function checkNativeImport(McpClient $owner, string $uid, int $healthy, int $table, int $second, bool $orphan): void {
		$nativeTable = Server::get(TableMapper::class)->find($table);
		$context = Server::get(ContextService::class)->importContext($nativeTable, [
			'name' => $orphan ? 'TB-49f imported view' : 'TB-49f imported duplicates', 'iconName' => 'apps',
			'nodes' => [
				['id' => 910, 'node_id' => $table, 'node_type' => 0, 'permissions' => 1],
				['id' => 911, 'node_id' => $second, 'node_type' => $orphan ? 1 : 0, 'permissions' => 4],
			],
			'pages' => [['id' => 720, 'page_type' => 'startpage', 'content' => [
				['node_rel_id' => 910, 'order' => 10], ['node_rel_id' => 911, 'order' => 20],
			]]],
		], $table);
		self::assertNotNull($context);
		$id = $context->getId();
		$this->cleanup[] = [$uid, '/ocs/v2.php/apps/tables/api/2/contexts/' . $id];
		$nodes = $this->context($uid, $id)['nodes'];
		self::assertSame([$table, $table], array_column($nodes, 'node_id'));
		self::assertSame($orphan ? [0, 1] : [0, 0], array_column($nodes, 'node_type'));
		$listing = $owner->tool(ApplicationSchema::LIST, ['limit' => 50]);
		self::assertTrue($listing->ok(), $listing->describe());
		$ids = array_column($listing->json()['applications'], 'id');
		self::assertContains($healthy, $ids);
		self::assertContains($id, $ids);
		$read = $owner->tool(ApplicationSchema::READ, ['application_id' => $id]);
		self::assertTrue($read->ok(), $read->describe());
		$items = $read->json()['application']['items'];
		if ($orphan) {
			self::assertSame([$table, $table], array_column($items, 'id'));
			self::assertSame(['table', 'view'], array_column($items, 'type'));
			self::assertFalse($items[1]['available']);
			self::assertArrayNotHasKey('title', $items[1]);
			$remove = ['application_id' => $id, 'changes' => [['action' => 'remove', 'type' => 'view', 'id' => $table]]];
			$plan = $this->plan($owner, ApplicationSchema::ITEMS, $remove);
			self::assertSame([$items[1]], $plan['removed']);
			self::assertSame('applied', $this->confirm($owner, ApplicationSchema::ITEMS, $remove)['status']);
			self::assertSame([0], array_column($this->context($uid, $id)['nodes'], 'node_type'));
			return;
		}
		self::assertSame([$table], array_column($items, 'id'));
		self::assertSame(['read', 'update'], $items[0]['permissions']);
		$denied = $owner->tool(ApplicationSchema::UPDATE, ['application_id' => $id, 'name' => 'TB-49f ambiguous']);
		self::assertFalse($denied->ok(), $denied->describe());
	}

	/** @param string $uid Native owner. @return int A real table whose ID cannot resolve as a view. */
	private function tableWithoutMatchingView(string $uid): int {
		$views = Server::get(ViewMapper::class);
		for ($i = 0; $i < 50; $i++) {
			$id = $this->table('TB-49f orphan destination', $uid);
			if ($views->findMany([$id]) === []) return $id;
		}
		self::fail('The import fixture requires a table without a matching view ID.');
	}

	/** @return void Delete fixture contexts before their tables, using the native API. */
	protected function tearDown(): void {
		foreach (array_reverse($this->cleanup) as [$uid, $path]) $this->request($uid, 'DELETE', $path);
		parent::tearDown();
	}

	/** @param string $title Fixture title. @param string $uid Native owner. @return int Native table ID. */
	private function table(string $title, string $uid): int {
		$base = '/index.php/apps/tables/api/1/tables';
		$row = $this->request($uid, 'POST', $base, ['title' => $title, 'emoji' => null]);
		$id = (int)$row['id'];
		$this->cleanup[] = [$uid, $base . '/' . $id];
		return $id;
	}

	/** @param string $uid Caller. @param int $id Current context. @return array Native context body. */
	private function context(string $uid, int $id): array {
		return $this->request($uid, 'GET', '/ocs/v2.php/apps/tables/api/2/contexts/' . $id)['ocs']['data'];
	}

	/** @param McpClient $client Caller. @param string $tool Tool. @param array $args Validated inputs. @return array MCP plan. */
	private function plan(McpClient $client, string $tool, array $args): array {
		$reply = $client->tool($tool, $args);
		self::assertTrue($reply->ok(), $reply->describe());
		return $reply->structured();
	}

	/** @param McpClient $client Caller. @param string $tool Tool. @param array $args Inputs. @return array MCP receipt. */
	private function confirm(McpClient $client, string $tool, array $args): array {
		$plan = $this->plan($client, $tool, $args);
		$reply = $client->tool($tool, $args + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']]);
		self::assertTrue($reply->ok(), $reply->describe());
		return $reply->json();
	}

	/** @param string $uid Caller. @param string $method HTTP method. @param string $path Native route. @param array $body Request body. @return array Native result. */
	private function request(string $uid, string $method, string $path, array $body = []): array {
		$credential = $this->native[$uid] ??= LoginFactory::basic($uid);
		$reply = Http::request($method, Http::BASE . $path, ['Authorization: ' . $credential->authorization(),
			'Content-Type: application/json', 'Accept: application/json', 'OCS-APIRequest: true'], json_encode($body, JSON_THROW_ON_ERROR));
		self::assertSame(200, $reply['status'], "$method $path: {$reply['body']}");
		return json_decode($reply['body'], true, flags: JSON_THROW_ON_ERROR);
	}
}
