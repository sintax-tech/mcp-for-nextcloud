<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Tables\Write;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Exclusion\ExclusionTestCase;
use OCA\Mcp\Tests\Integration\Support\{Http, ToolReply};
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\{File, NotFoundException};
use OCP\Server;

/** A table of its own for each test of tables_import_file, files in Files and the calls over the production endpoint. */
abstract class ImportCellTestCase extends ExclusionTestCase {
	protected const TOOL = 'tables_import_file';
	protected const OWNER = WriteCellScene::OWNER;

	protected int $table;
	/** @var array<string, int> columns of the table, by title */
	protected array $columns;

	/** @return void runs only in a Tables cell; the owner has a new table and may import into it */
	protected function setUp(): void {
		parent::setUp();
		if (getenv('MCP_IT_WITH_TABLES') !== '1') {
			$this->markTestSkipped('Tables cell only (MCP_IT_WITH_TABLES=1)');
		}
		$policy = Server::get(GrantPolicy::class);
		$policy->setEligible(self::OWNER, true);
		$policy->setConnected(self::OWNER, true);
		foreach (['tables' => ['read', 'import_file'], 'files' => ['read']] as $module => $operations) {
			foreach ($operations as $operation) {
				$policy->setGrant(self::OWNER, $module, $operation, true);
			}
		}
		$this->later(fn () => $this->deleteQuietly(self::OWNER, $this->run));
		[$this->table, $this->columns] = $this->newTable();
	}

	/**
	 * Whether the release of this cell has the importer that was read. A test ends here for any other one, after it checked
	 * that such a release, whose importer adds the columns it was told to leave out, does not have the tool.
	 *
	 * @return bool whether the tool is to be tested
	 */
	protected function offered(): bool {
		$offered = in_array(getenv('MCP_IT_TABLES_VERSION'), ['2.4.0', '2.5.0'], true);
		$this->assertSame($offered, in_array(self::TOOL, $this->mcp(self::OWNER)->listToolNames(), true), 'Tables ' . getenv('MCP_IT_TABLES_VERSION'));
		if (!$offered) {
			$reply = $this->call('/any.csv');
			$this->assertFalse($reply->ok(), $reply->describe());
			$this->assertStringContainsString('Unknown tool', $reply->describe());
		}
		return $offered;
	}

	/** @return array{int, array<string, int>} a table of the owner, removed after the test, and its columns by title */
	protected function newTable(): array {
		$table = (int)$this->api('POST', '/api/1/tables', ['title' => 'TB-49e ' . $this->run, 'emoji' => null])['id'];
		$this->later(fn () => $this->api('DELETE', "/api/1/tables/$table"));
		$options = json_encode([['id' => 1, 'label' => 'Open'], ['id' => 2, 'label' => 'Done']], JSON_THROW_ON_ERROR);
		$columns = [];
		foreach ([['title' => 'Title', 'type' => 'text', 'subtype' => 'line', 'mandatory' => true], ['title' => 'Amount', 'type' => 'number', 'subtype' => '', 'numberDecimals' => 2, 'numberMin' => 0, 'numberMax' => 1000],
			['title' => 'Day', 'type' => 'datetime', 'subtype' => 'date'], ['title' => 'Status', 'type' => 'selection', 'subtype' => '', 'selectionOptions' => $options]] as $column) {
			$columns[$column['title']] = (int)$this->api('POST', "/api/1/tables/$table/columns", $column + ['mandatory' => false, 'description' => ''])['id'];
		}
		return [$table, $columns];
	}

	/** @param string $name file name @param string $content bytes @return string path of the owner's file, written or replaced */
	protected function put(string $name, string $content): string {
		$folder = $this->ensureFolder(self::OWNER, $this->run);
		$file = $folder->nodeExists($name) ? $folder->get($name) : $folder->newFile($name);
		$this->assertInstanceOf(File::class, $file);
		$file->putContent($content);
		return "/$this->run/$name";
	}

	/** @param string $path file @param array<string, mixed> $more further arguments @return ToolReply answer of the tool */
	protected function call(string $path, array $more = []): ToolReply {
		return $this->mcp(self::OWNER)->tool(self::TOOL, ['table_id' => $this->table, 'path' => $path] + $more);
	}

	/** @param string $path file @return array<string, mixed> its plan */
	protected function plan(string $path): array {
		$reply = $this->call($path);
		$this->assertTrue($reply->ok(), $reply->describe());
		$this->assertTrue($reply->structured()['requiresConfirmation'] ?? false, $reply->describe());
		return $reply->structured();
	}

	/** @param string $path file @param array<string, mixed> $plan approved plan @param array<string, mixed> $more further arguments @return array<string, mixed> receipt, or the new plan */
	protected function confirmed(string $path, array $plan, array $more = []): array {
		$reply = $this->call($path, ['confirm' => true, 'plan_state' => $plan['plan_state']] + $more);
		$this->assertSame(200, $reply->status, $reply->describe());
		return $reply->structured();
	}

	/** @param string $path file @return void plans and imports it */
	protected function imported(string $path): void {
		$this->assertArrayHasKey('batch', $this->confirmed($path, $this->plan($path)));
	}

	/** @param string $path file @param array<string, mixed> $plan its plan @param array<string, mixed> $change what happens once the import made its copy @return array<string, mixed> answer to the confirmed call */
	protected function interrupted(string $path, array $plan, array $change): array {
		$answer = WriteActor::run(self::OWNER, 'call', ['tool' => self::TOOL, 'atCopy' => $change + ['authorization' => $this->login(self::OWNER)->authorization()],
			'arguments' => ['table_id' => $this->table, 'path' => $path, 'confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']]]);
		$this->assertTrue($answer['atCopy'], 'the change came: ' . $answer['text']);
		$this->assertFalse($answer['isError'], $answer['text']);
		return $answer['structured'];
	}

	/** @return list<string> copies of this app left in the app data of Tables */
	protected function copies(): array {
		try {
			$files = Server::get(IAppDataFactory::class)->get('tables')->getFolder('import')->getDirectoryListing();
		} catch (NotFoundException) {
			return [];
		}
		return array_values(array_filter(array_map(static fn (object $file): string => $file->getName(), $files), static fn (string $name): bool => str_starts_with($name, 'mcp_')));
	}

	/** @param int $table table @return array<int, array<int, mixed>> its rows by id, read through Tables */
	protected function stored(int $table): array {
		$rows = [];
		foreach (WriteActor::run(self::OWNER, 'native', ['table_id' => $table])['rows'] as $row) {
			$rows[$row['id']] = array_column($row['data'], 'value', 'columnId');
		}
		ksort($rows);
		return $rows;
	}

	/** @param int $table table @param array<string, int> $columns its columns @return list<array<string, mixed>> its rows in order, by column title */
	protected function byTitle(int $table, array $columns): array {
		return array_map(static fn (array $row): array => array_map(static fn (int $id): mixed => $row[$id] ?? null, $columns), array_values($this->stored($table)));
	}

	/** @param string $method HTTP method @param string $path path within the Tables app @param array<string, mixed> $body JSON body @return array<mixed> answer to the owner */
	protected function api(string $method, string $path, array $body = []): array {
		$response = Http::request($method, Http::BASE . '/index.php/apps/tables' . $path, ['Authorization: ' . $this->login(self::OWNER)->authorization(),
			'Content-Type: application/json', 'Accept: application/json', 'OCS-APIRequest: true'], $method === 'GET' ? null : json_encode($body, JSON_THROW_ON_ERROR));
		$this->assertSame(200, $response['status'], "$method $path: {$response['body']}");
		return json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
	}

	/** @param string $method HTTP method @param string $path path within the second API of Tables @param array<string, mixed> $body JSON body @return array<string|int, mixed> its data */
	protected function ocs(string $method, string $path, array $body = []): array {
		$response = Http::request($method, Http::BASE . '/ocs/v2.php/apps/tables/api/2' . $path, ['Authorization: ' . $this->login(self::OWNER)->authorization(),
			'Content-Type: application/json', 'Accept: application/json', 'OCS-APIRequest: true'], json_encode($body, JSON_THROW_ON_ERROR));
		$this->assertSame(200, $response['status'], "$method $path: {$response['body']}");
		return json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['ocs']['data'];
	}
}
