<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Tables;

use OCA\Mcp\Tests\Integration\Support\{Credential, Http, LoginFactory};
use OCA\Mcp\Tests\Integration\Tables\Write\WriteCellScene;

/** Two owned tables and a cross-table relation, provisioned/removed exclusively through the official native REST API. */
final class TablesScopeScene {
	/** @var list<int> Tables created by this fixture only. */
	private array $created = [];
	private Credential $login;
	public int $source;
	public int $destination;
	public int $plain;
	public int $label;
	public int $relation;
	public int $sourceRow;
	public int $relatedRow;
	public int $view;
	/** Creates a credential, not a native resource. */
	public function __construct() { $this->login = LoginFactory::basic(WriteCellScene::OWNER); }
	/** @return void Metadata and rows through the exact same native endpoint used by seed-write.php. */
	public function seed(): void {
		$this->destination = $this->table('Scope excluded destination');
		$this->label = $this->column($this->destination, ['title' => 'Destination label', 'type' => 'text', 'subtype' => 'line']);
		$this->relatedRow = $this->api('POST', 'tables/' . $this->destination . '/rows', ['data' => [$this->label => 'Related private value']])['id'];
		$this->source = $this->table('Scope source visible by view');
		$this->plain = $this->column($this->source, ['title' => 'Public value', 'type' => 'text', 'subtype' => 'line']);
		$this->relation = $this->column($this->source, ['title' => 'Foreign relation', 'type' => 'relation', 'customSettings' => [
			'relationType' => 'table', 'targetId' => $this->destination, 'labelColumn' => $this->label,
		]]);
		$this->sourceRow = $this->api('POST', 'tables/' . $this->source . '/rows', ['data' => [$this->plain => 'Visible source value', $this->relation => $this->relatedRow]])['id'];
		$this->view = $this->api('POST', 'tables/' . $this->source . '/views', ['title' => 'Scope shared view', 'emoji' => null])['id'];
		$this->configure([]);
		foreach ([WriteCellScene::READER => [true, false], WriteCellScene::VIEWER => [false, true]] as $uid => [$read, $create]) {
			$this->api('POST', 'shares', ['nodeId' => $this->view, 'nodeType' => 'view', 'receiver' => $uid, 'receiverType' => 'user',
				'permissionRead' => $read, 'permissionCreate' => $create, 'permissionUpdate' => false]);
		}
	}
	/** @param list<list<array<string,mixed>>> $filter Saved native rules. @return void */
	public function configure(array $filter): void {
		$settings = array_map(static fn (int $id, int $order): array => ['columnId' => $id, 'order' => $order, 'readonly' => false, 'mandatory' => false], [$this->plain, $this->relation], [0, 1]);
		$this->api('PUT', 'views/' . $this->view, ['data' => ['columnSettings' => json_encode($settings, JSON_THROW_ON_ERROR), 'filter' => json_encode($filter, JSON_THROW_ON_ERROR), 'sort' => '[]']]);
	}
	/** @param string $method Native method. @param string $path Below api/1. @param array<string,mixed>|null $body Native input. @return array<string|int,mixed> Synthetic native result. */
	public function api(string $method, string $path, ?array $body = null): array {
		$response = Http::request($method, Http::BASE . '/index.php/apps/tables/api/1/' . $path,
			['Authorization: ' . $this->login->authorization(), 'Accept: application/json', 'Content-Type: application/json', 'OCS-APIRequest: true'],
			$body === null ? null : json_encode($body, JSON_THROW_ON_ERROR));
		if ($response['status'] !== 200) throw new \RuntimeException('Native Tables scope fixture failed: ' . $method . ' status=' . $response['status']);
		$data = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
		return $data['ocs']['data'] ?? $data;
	}
	/** @return void Delete only this fixture's native Tables resources, source before relation destination. */
	public function close(): void { foreach (array_reverse($this->created) as $id) $this->api('DELETE', 'tables/' . $id); $this->created = []; }
	/** @param string $title Synthetic title. @return int Created native identity. */
	private function table(string $title): int {
		$id = $this->api('POST', 'tables', ['title' => $title, 'emoji' => null])['id'];
		$this->created[] = $id;
		return $id;
	}
	/** @param int $table Parent. @param array<string,mixed> $fields Native column. @return int Created identity. */
	private function column(int $table, array $fields): int { return $this->api('POST', 'tables/' . $table . '/columns', $fields + ['subtype' => '', 'mandatory' => false, 'description' => ''])['id']; }
}
