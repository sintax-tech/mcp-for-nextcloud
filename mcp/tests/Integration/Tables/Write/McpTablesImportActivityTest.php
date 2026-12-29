<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Tables\Write;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Activity\{WriteActivity, WriteActivitySetting};
use OCA\Mcp\Tests\Integration\Support\{Http, NativeAppConfigSnapshot};
use OCP\{IAppConfig, IConfig, Server};
use PHPUnit\Framework\Attributes\Group;

/** The event of an import in the real Activity app: it links the table for as long as the person who imported can open it. */
#[Group('tables')]
final class McpTablesImportActivityTest extends ImportCellTestCase {
	/** Imports into a table of somebody else, so the access can be taken back while the table stays. */
	private const IMPORTER = WriteCellScene::SHARED;

	/** @return void the link is there while the table is shared with the person, and only it goes when the share does */
	public function testTheLinkOfAnImportFollowsTheAccessToTheTable(): void {
		if (!$this->offered()) {
			return;
		}
		$snapshot = new NativeAppConfigSnapshot(Server::get(IAppConfig::class), Server::get(IConfig::class), 'mcp');
		$this->later(static fn () => $snapshot->restore());
		$policy = Server::get(GrantPolicy::class);
		$policy->setEligible(self::IMPORTER, true);
		$policy->setConnected(self::IMPORTER, true);
		foreach ([['tables', 'read'], ['tables', 'import_file'], ['files', 'read']] as [$module, $operation]) {
			$policy->setGrant(self::IMPORTER, $module, $operation, true);
		}
		Server::get(WriteActivitySetting::class)->setEnabled(true);

		$share = $this->api('POST', '/api/1/shares', ['nodeId' => $this->table, 'nodeType' => 'table', 'receiver' => self::IMPORTER, 'receiverType' => 'user',
			'permissionRead' => true, 'permissionCreate' => true]);
		$this->ensureFolder(self::IMPORTER, $this->run)->newFile('activity.csv', SheetFile::csv([['Title'], ['First']]));
		$this->later(fn () => $this->deleteQuietly(self::IMPORTER, $this->run));
		$arguments = ['table_id' => $this->table, 'path' => "/$this->run/activity.csv"];
		$client = $this->mcp(self::IMPORTER);
		$plan = $client->tool(self::TOOL, $arguments);
		$this->assertTrue($plan->structured()['requiresConfirmation'] ?? false, $plan->describe());
		$reply = $client->tool(self::TOOL, $arguments + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan->structured()['plan_state']]);
		$this->assertSame(1, $reply->structured()['batch']['applied'] ?? null, $reply->describe());

		$before = $this->latest();
		$this->assertStringContainsString('/apps/tables', $before['link']);
		$this->assertStringEndsWith('#/table/' . $this->table, $before['link']);
		$this->assertStringNotContainsString('activity.csv', json_encode($before, JSON_THROW_ON_ERROR));

		$this->api('DELETE', '/api/1/shares/' . $share['id']);
		$after = $this->latest();
		$this->assertSame('', $after['link'], 'the access is gone');
		unset($before['link'], $after['link']);
		$this->assertSame($before, $after);
	}

	/** @return array<string, mixed> the newest event of an MCP write, as the importer reads it in Activity */
	private function latest(): array {
		$response = Http::request('GET', Http::BASE . '/ocs/v2.php/apps/activity/api/v2/activity/' . WriteActivity::TYPE . '?format=json',
			['Authorization: ' . $this->login(self::IMPORTER)->authorization(), 'Accept: application/json', 'OCS-APIRequest: true']);
		$this->assertSame(200, $response['status'], $response['body']);
		return json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR)['ocs']['data'][0];
	}
}
