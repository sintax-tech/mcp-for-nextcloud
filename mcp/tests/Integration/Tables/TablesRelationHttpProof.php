<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Tables;
namespace OCA\Mcp\Tests\Integration\Tables;

use OCA\Mcp\Tests\Integration\Support\{Http, LoginFactory, McpClient};
use OCA\Mcp\Tests\Integration\Tables\Write\WriteCellScene;
use PHPUnit\Framework\Assert;
use RuntimeException;

/** Relation columns over HTTP: the target is listed, the column is created, a row relates to it and the calls of the Tables screen read it back. */
final class TablesRelationHttpProof {
	/** @param McpClient $client Owner Bearer client with the schema and create permissions. @param TablesSchemaScene $native Independent native observations and cleanup. */
	private function __construct(private McpClient $client, private TablesSchemaScene $native) {
	}

	/**
	 * @param McpClient $client Owner Bearer client with the schema and create permissions.
	 * @param TablesSchemaScene $native Independent native observations and cleanup.
	 * @param int $table Disposable table that gets the relation.
	 * @return void Versions without the native check do not list the tool and refuse the type.
	 */
	public static function run(McpClient $client, TablesSchemaScene $native, int $table): void {
		$proof = new self($client, $native);
		if (!in_array(getenv('MCP_IT_TABLES_VERSION'), ['2.4.0', '2.5.0'], true)) {
			Assert::assertSame('Unknown tool', $client->tool('tables_list_relation_targets', [])->body['error']['message'] ?? null);
			$proof->refused($table, 'table', $table, $table);
			return;
		}
		$target = $proof->apply('tables_create_table', ['title' => 'Relation cities'])['id'];
		$foreign = null;
		try {
			$label = $proof->apply('tables_create_column', ['table_id' => $target, 'title' => 'City', 'type' => 'text', 'subtype' => 'line'])['id'];
			$proof->row($target, $label, 'Curitiba');
			$city = $native->api('GET', "tables/$target/rows")[0]['id'];
			$listed = $client->tool('tables_list_relation_targets', ['limit' => 200]);
			Assert::assertTrue($listed->ok(), $listed->describe());
			$found = array_values(array_filter($listed->json()['targets'], static fn (array $t): bool => $t['type'] === 'table' && $t['id'] === $target));
			Assert::assertSame([[true, [$label]]], array_map(static fn (array $t): array => [$t['usable'], array_column($t['labelColumns'], 'id')], $found));

			$column = $proof->apply('tables_create_column', $proof->request($table, 'table', $target, $label) + ['technical_name' => 'home_city']);
			Assert::assertSame(['relation', 'table', $target, $label, 'home_city'], [$column['type'], $column['relationType'], $column['targetId'], $column['labelColumn'], $column['technicalName']]);
			$stored = array_values(array_filter($native->api('GET', "tables/$table/columns"), static fn (array $c): bool => $c['id'] === $column['id']))[0];
			Assert::assertSame(['relation', '', 'home_city'], [$stored['type'], $stored['subtype'], $stored['technicalName']]);
			Assert::assertSame(['relationType' => 'table', 'targetId' => $target, 'labelColumn' => $label], array_intersect_key($stored['customSettings'], ['relationType' => 1, 'targetId' => 1, 'labelColumn' => 1]));

			$proof->row($table, $column['id'], $city);
			$cells = array_merge(...array_column($native->api('GET', "tables/$table/rows"), 'data'));
			$values = array_column(array_filter($cells, static fn (array $cell): bool => $cell['columnId'] === $column['id']), 'value');
			// Tables answers with the raw cell of the database, whose number may be text.
			Assert::assertSame([(string)$city], array_map(strval(...), $values), json_encode($cells, JSON_THROW_ON_ERROR));
			Assert::assertStringContainsString('Curitiba', json_encode($native->api('GET', "tables/$table/relations"), JSON_THROW_ON_ERROR), 'the screen reads the label from here');

			$foreign = self::reader('POST', 'tables', ['title' => 'Private cities', 'emoji' => '', 'template' => 'custom']);
			$foreignLabel = self::reader('POST', "tables/{$foreign['id']}/columns", ['title' => 'Private city', 'type' => 'text', 'subtype' => 'line', 'mandatory' => false])['id'];
			$refusal = $proof->refused($table, 'table', $foreign['id'], $foreignLabel);
			Assert::assertSame($refusal, $proof->refused($table, 'table', 999999999, 999999999), 'a private target and a missing one are told apart by nothing');
			Assert::assertStringNotContainsString('Private', $refusal);
		} finally {
			if ($foreign !== null) self::reader('DELETE', 'tables/' . $foreign['id']);
			$native->api('DELETE', "tables/$target");
		}
	}

	/** @param int $table Source. @param string $type table or view. @param int $target Target. @param int $label Label column. @return array<string,mixed> Request of a new relation. */
	private function request(int $table, string $type, int $target, int $label): array {
		return ['table_id' => $table, 'title' => 'Home city', 'type' => 'relation', 'subtype' => '', 'relation' => ['target_type' => $type, 'target_id' => $target, 'label_column_id' => $label]];
	}

	/** @param int $table Source. @param string $type table or view. @param int $target Target. @param int $label Label column. @return string Refusal of a request that wrote nothing. */
	private function refused(int $table, string $type, int $target, int $label): string {
		$before = TablesSchemaScene::snapshot();
		$reply = $this->client->tool('tables_create_column', $this->request($table, $type, $target, $label));
		Assert::assertFalse($reply->ok(), $reply->describe());
		Assert::assertSame($before, TablesSchemaScene::snapshot());
		return $reply->text();
	}

	/** @param int $table Table. @param int $column Column. @param mixed $value Its value in a new row. @return void */
	private function row(int $table, int $column, mixed $value): void {
		$this->confirm('tables_create_row', ['table_id' => $table, 'cells' => [['column_id' => $column, 'value' => $value]]]);
	}

	/** @param string $tool Schema tool. @param array<string,mixed> $args Request. @return array<string,mixed> Verified native observation. */
	private function apply(string $tool, array $args): array {
		$receipt = $this->confirm($tool, $args);
		Assert::assertSame('observed', $receipt['status'], json_encode($receipt, JSON_THROW_ON_ERROR));
		return $receipt['observed'];
	}

	/** @param string $tool Writing tool. @param array<string,mixed> $args Request. @return array<string,mixed> Receipt of the approved plan. */
	private function confirm(string $tool, array $args): array {
		$before = TablesSchemaScene::snapshot();
		$plan = $this->client->tool($tool, $args);
		Assert::assertTrue($plan->ok(), $plan->describe());
		Assert::assertSame($before, TablesSchemaScene::snapshot(), 'a plan writes nothing');
		$reply = $this->client->tool($tool, $args + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']]);
		Assert::assertTrue($reply->ok(), $reply->describe());
		return $reply->json();
	}

	/** @param string $method HTTP method. @param string $path Native path after api/1. @param array<string,mixed> $body Native fields. @return array<string,mixed> Native answer to another account. */
	private static function reader(string $method, string $path, array $body = []): array {
		$reply = Http::request($method, Http::BASE . '/index.php/apps/tables/api/1/' . $path,
			['Authorization: ' . LoginFactory::basic(WriteCellScene::READER)->authorization(), 'Accept: application/json', 'Content-Type: application/json', 'OCS-APIRequest: true'],
			json_encode((object)$body, JSON_THROW_ON_ERROR));
		if ($reply['status'] !== 200) throw new RuntimeException('Tables native call failed: status=' . $reply['status']);
		return json_decode($reply['body'], true, 512, JSON_THROW_ON_ERROR);
	}
}
