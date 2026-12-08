<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Tables;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\Db\{PolicyStateMapper, ResourceScopeMapper};
use OCA\Mcp\Tests\Integration\Tables\Write\WriteCellScene;
use OCP\Config\IUserConfig;
use OCP\{IConfig, Server};

/** Captures/restores the disposable scope actors through the official writer and preserves absent preferences. */
final class TablesScopeActors {
	/** @var array<string,array<string,array{raw:?string,allowed:bool}>> Before prerequisites/grants. */
	private array $before = [];
	/** @var array<string,list<string>|null> Before table selections. */
	private array $scopes = [];
	/** @return void Enable only synthetic harness actors, recording their previous policy first. */
	public function enable(): void {
		$policy = Server::get(GrantPolicy::class);
		$config = Server::get(IConfig::class);
		foreach ([WriteCellScene::OWNER, WriteCellScene::READER, WriteCellScene::VIEWER] as $uid) {
			$this->scopes[$uid] = Server::get(ResourceScopeMapper::class)->forModule($uid, 'tables')['items'] ?? null;
			$cells = ['eligible' => $policy->eligible($uid), 'connected' => $policy->connected($uid)];
			foreach (['read', 'create', 'edit', 'schema', 'share'] as $op) $cells['grant_tables_' . $op] = $policy->granted($uid, 'tables', $op);
			$keys = $config->getUserKeys($uid, 'mcp');
			foreach ($cells as $key => $allowed) $this->before[$uid][$key] = ['raw' => in_array($key, $keys, true) ? $config->getUserValue($uid, 'mcp', $key) : null, 'allowed' => $allowed];
		}
		foreach (array_keys($this->before) as $uid) {
			$policy->setEligible($uid, true);
			$policy->setConnected($uid, true);
			foreach (['read', 'create', 'edit', 'schema', 'share'] as $op) $policy->setGrant($uid, 'tables', $op, true);
		}
	}
	/** @param string $uid Fixture actor. @param list<int>|list<string>|null $ids Selection. @return void */
	public function scope(string $uid, ?array $ids): void {
		Server::get(PolicyWriter::class)->setResourceScope(Server::get(PolicyStateMapper::class)->state()['revision'], 'admin', $uid, 'tables', $ids === null ? null : array_map('strval', $ids));
	}
	/** @return void Restore selections before native resource deletion, then exact preferences. */
	public function restore(): void {
		foreach ($this->scopes as $uid => $ids) $this->scope($uid, $ids);
		$policy = Server::get(GrantPolicy::class);
		$config = Server::get(IConfig::class);
		foreach ($this->before as $uid => $cells) {
			foreach ($cells as $key => $value) {
				if ($key === 'eligible') $policy->setEligible($uid, $value['allowed']);
				elseif ($key === 'connected') $policy->setConnected($uid, $value['allowed']);
				else $policy->setGrant($uid, 'tables', substr($key, strlen('grant_tables_')), $value['allowed']);
				$value['raw'] === null ? $config->deleteUserValue($uid, 'mcp', $key) : $config->setUserValue($uid, 'mcp', $key, $value['raw']);
			}
			Server::get(IUserConfig::class)->clearCache($uid, false);
		}
		$this->scopes = $this->before = [];
	}
}
