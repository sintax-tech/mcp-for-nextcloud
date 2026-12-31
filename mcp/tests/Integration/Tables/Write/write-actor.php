<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * One user of the row write integration test, in its own CLI request (see WriteActor). Actions:
 * - call: one tools/call of tables_create_row, tables_create_rows, tables_update_row or tables_import_file through the real ToolRegistry, with or without
 *   confirm; the session holds the input's `session` user (default: the user, "" for no session user); with
 *   `failAfterInsert` a listener of the Tables app's RowAddedEvent throws, after RowService wrote the row; with
 *   `during` a listener of that event sends another user's requests to the server once, after the given row, or takes the
 *   access of the user away in another process, as an administrator does meanwhile, or `end`s the process there, by itself
 *   or killed, or `exchange`s the bytes of a file of the user, or `adds` a row to a table itself, as another app that listens;
 *   with `atCopy` the file of the user gets
 *   other bytes or is deleted, or requests are sent, once the import checked everything and made its copy for Tables;
 * - read-sheet: what the reader of the import makes of a file, and the most memory the process needed for it; with `room`
 *   the process may only take that many bytes more once everything is loaded;
 * - withdraw: takes away the `grant` to create rows, or leaves the table out of the `scope`;
 * - native: every row of a table as RowService::findAllByTable() and formatRows() give it to the user (session = user);
 * - column-limit: sets the numberMax of a column of the scene through ColumnMapper, as a column edit stores it, and
 *   answers the previous one, so a test can change a limit between a plan and its confirmation and restore it.
 */

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\Db\PolicyStateMapper;
use OCA\Mcp\Tests\Integration\Tables\Write\{WriteActor, WriteCellScene};
use OCA\Mcp\Modules\Tables\Integration\{SheetReader, TablesWriteCapabilities};
use OCA\Mcp\Modules\Tables\TablesModule;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Tests\Integration\Support\Http;
use OCP\App\IAppManager;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\{IRootFolder, Node};
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use Psr\Log\LoggerInterface;

require dirname(__DIR__, 2) . '/bootstrap.php';
[, $uid, $action] = $argv;
$in = json_decode((string)stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$session = $in['session'] ?? $uid;
if (!in_array($uid, WriteCellScene::USERS, true) || ($session !== '' && !in_array($session, WriteCellScene::USERS, true))) {
	throw new RuntimeException('Not a user of the disposable row write scene');
}
$users = Server::get(IUserManager::class);
Server::get(IUserSession::class)->setUser($session === '' ? null : $users->get($session));
$apps = Server::get(IAppManager::class);
if (!$apps->isEnabledForAnyone('tables')) {
	throw new RuntimeException('Tables must be provisioned; this scenario never skips inside a Tables cell');
}
$apps->loadApp('tables');

$send = static function (string $authorization, array $requests): void {
	foreach ($requests as [$method, $path, $body]) {
		$response = Http::request($method, Http::BASE . $path, ['Authorization: ' . $authorization, 'Content-Type: application/json',
			'Accept: application/json, text/event-stream', 'OCS-APIRequest: true'], json_encode($body, JSON_THROW_ON_ERROR));
		if ($response['status'] !== 200) {
			fwrite(STDERR, "$method $path answered {$response['status']}: {$response['body']}");
			exit(1);
		}
	}
};

switch ($action) {
	case 'call':
		if (!in_array($in['tool'], ['tables_create_row', 'tables_create_rows', 'tables_update_row', 'tables_import_file'], true)) {
			throw new RuntimeException('Only the row write tools');
		}
		if (($in['failAfterInsert'] ?? false) === true) {
			Server::get(IEventDispatcher::class)->addListener('OCA\\Tables\\Event\\RowAddedEvent', static function (): void {
				throw new RuntimeException('listener failed after the insert');
			});
		}
		if (isset($in['during'])) {
			// Somebody else's requests, sent once, right after Tables stored that row of this call.
			['row' => $row, 'authorization' => $authorization, 'requests' => $requests] = $in['during'];
			$withdraw = $in['during']['withdraw'] ?? null;
			$end = $in['during']['end'] ?? null;
			$exchange = $in['during']['exchange'] ?? null;
			$adds = $in['during']['adds'] ?? null;
			Server::get(IEventDispatcher::class)->addListener('OCA\\Tables\\Event\\RowAddedEvent', static function () use (&$row, $authorization, $requests, $withdraw, $end, $exchange, $adds, $uid, $send): void {
				if (--$row !== 0) {
					return;
				}
				if ($withdraw !== null) {
					WriteActor::run($uid, 'withdraw', ['what' => $withdraw]);
				}
				$send($authorization, $requests);
				if ($exchange !== null) {
					Server::get(IRootFolder::class)->getUserFolder($uid)->get($exchange['path'])->putContent($exchange['content']);
				}
				if ($adds !== null) {
					Server::get('OCA\\Tables\\Service\\RowService')->create($adds['table'], null, $adds['data']);
				}
				if ($end === 'kill') {
					posix_kill(getmypid(), SIGKILL);
				}
				if ($end === 'exit') {
					exit(3);
				}
			});
		}
		if (isset($in['atCopy'])) {
			$at = $in['atCopy'];
			$root = Server::get(IRootFolder::class);
			$root->listen('\\OC\\Files', 'postWrite', static function (Node $node) use (&$at, $root, $uid, $send): void {
				if ($at === null || preg_match('~/tables/import/mcp_[^/]+$~', $node->getPath()) !== 1) {
					return;
				}
				[$now, $at] = [$at, null];
				if (isset($now['content'])) {
					$root->getUserFolder($uid)->get($now['path'])->putContent($now['content']);
				}
				if (isset($now['delete'])) {
					$root->getUserFolder($uid)->get($now['path'])->delete();
				}
				$send((string)($now['authorization'] ?? ''), $now['requests'] ?? []);
			});
		}
		$policy = Server::get(GrantPolicy::class);
		$registry = new ToolRegistry([Server::get(TablesModule::class)], $policy, $apps, $users, Server::get(LoggerInterface::class),
			capabilities: new CapabilityRegistry([Server::get(TablesWriteCapabilities::class)], Server::get(LoggerInterface::class)));
		$result = $policy->within($uid, static fn (): array => $registry->call($in['tool'], $in['arguments'], $uid));
		$out = ['isError' => ($result['isError'] ?? false) === true, 'text' => (string)($result['content'][0]['text'] ?? ''),
			'structured' => $result['structuredContent'] ?? null] + (isset($in['atCopy']) ? ['atCopy' => $at === null] : []);
		break;
	case 'read-sheet':
		$content = (string)base64_decode($in['content'], true);
		$name = (string)$in['name'];
		$room = $in['room'] ?? null;
		unset($in);
		$reader = Server::get(SheetReader::class);
		if ($room !== null) {
			ini_set('memory_limit', (string)(memory_get_usage(true) + $room));
		}
		try {
			$sheet = $reader->read($name, $content);
			$out = ['refused' => null, 'rows' => count($sheet->rows)];
		} catch (ToolFailure $refusal) {
			$out = ['refused' => $refusal->getMessage(), 'rows' => 0];
		}
		$out['peak'] = memory_get_peak_usage(true);
		break;
	case 'withdraw':
		$in['what'] === 'scope'
			? Server::get(PolicyWriter::class)->setResourceScope(Server::get(PolicyStateMapper::class)->state()['revision'], 'admin', $uid, 'tables', [])
			: Server::get(GrantPolicy::class)->setGrant($uid, 'tables', 'create', false);
		$out = [];
		break;
	case 'native':
		$rows = Server::get('OCA\\Tables\\Service\\RowService');
		$out = ['rows' => array_map(static fn (array $row): array => ['id' => (int)$row['id'], 'createdBy' => $row['createdBy'], 'lastEditBy' => $row['lastEditBy'],
			'data' => $row['data']], $rows->formatRows($rows->findAllByTable((int)$in['table_id'], $uid, null, null)))];
		break;
	case 'column-limit':
		$columnId = (int)$in['column'];
		if (!in_array($columnId, WriteCellScene::ids()['columns'], true)) {
			throw new RuntimeException('Not a column of the disposable row write scene');
		}
		$columns = Server::get('OCA\\Tables\\Db\\ColumnMapper');
		$entity = $columns->find($columnId);
		$out = ['previous' => $entity->getNumberMax()];
		$entity->setNumberMax($in['numberMax'] === null ? null : (float)$in['numberMax']);
		$columns->update($entity);
		break;
	default:
		throw new RuntimeException('Unknown action ' . $action);
}
echo json_encode($out, JSON_THROW_ON_ERROR);
