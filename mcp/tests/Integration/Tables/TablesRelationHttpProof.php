<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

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
			$proof->row($target, $label, 'Londrina');
			$city = min(array_column($native->api('GET', "tables/$target/rows"), 'id'));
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

			$proof->sharedWithAReader($table, $target, $label);

			$foreign = self::reader('POST', 'tables', ['title' => 'Private cities', 'emoji' => '', 'template' => 'custom']);
			$foreignLabel = self::reader('POST', "tables/{$foreign['id']}/columns", ['title' => 'Private city', 'type' => 'text', 'subtype' => 'line', 'mandatory' => false])['id'];
			$refusal = $proof->refused($table, 'table', $foreign['id'], $foreignLabel);
			Assert::assertSame($refusal, $proof->refused($table, 'table', 999999999, 999999999), 'a private target and a missing one are told apart by nothing');
			Assert::assertStringNotContainsString('Private', $refusal);
			$proof->accessLostToTheTarget($table, $foreign['id'], $foreignLabel);
		} finally {
			if ($foreign !== null) self::reader('DELETE', 'tables/' . $foreign['id']);
			$native->api('DELETE', "tables/$target");
		}
	}

	/**
	 * What somebody who opens the source, and has no access to the target, receives from Tables: every row of the related
	 * table, linked or not. A view that depends on the reader is refused, and one with a fixed filter gives its own rows.
	 *
	 * @param int $table Source with one relation to the target. @param int $target Private target with two rows. @param int $label Its label column. @return void
	 */
	private function sharedWithAReader(int $table, int $target, int $label): void {
		self::owner('POST', 'shares', ['nodeId' => $table, 'nodeType' => 'table', 'receiver' => WriteCellScene::READER, 'receiverType' => 'user', 'permissionRead' => true]);
		Assert::assertNotSame(200, self::status(WriteCellScene::READER, 'GET', "tables/$target/rows")['status'], 'the target itself stays private');
		$received = json_encode(self::reader('GET', "tables/$table/relations"), JSON_THROW_ON_ERROR);
		Assert::assertStringContainsString('Curitiba', $received);
		Assert::assertStringContainsString('Londrina', $received, 'a row that nothing links to is received too');

		$view = $this->apply('tables_create_view', ['table_id' => $target, 'title' => 'Chosen cities'])['id'];
		foreach (['@me' => false, 'Curitiba' => true] as $value => $usable) {
			// Written as the Tables screen does: MCP itself takes no placeholder in a text rule.
			self::owner('PUT', "views/$view", ['data' => ['columnSettings' => [['columnId' => $label, 'order' => 0]],
				'filter' => [[['columnId' => $label, 'operator' => 'is-equal', 'value' => $value]]]]]);
			$listed = $this->client->tool('tables_list_relation_targets', ['limit' => 200])->json()['targets'];
			$found = array_values(array_filter($listed, static fn (array $t): bool => $t['type'] === 'view' && $t['id'] === $view));
			Assert::assertSame([$usable], array_column($found, 'usable'), $value);
			Assert::assertArrayNotHasKey('tableId', $found[0]);
			if (!$usable) Assert::assertStringContainsString('depends on who opens it', $this->refused($table, 'view', $view, $label));
		}
		$args = ['title' => 'Chosen city'] + $this->request($table, 'view', $view, $label);
		$plan = $this->client->tool('tables_create_column', $args)->structured();
		Assert::assertTrue($plan['shared']);
		$before = TablesSchemaScene::snapshot();
		$approved = $args + ['confirm' => true, 'plan_state' => $plan['plan_state']];
		Assert::assertStringContainsString('every row', $this->client->tool('tables_create_column', $approved)->json()['message']);
		Assert::assertSame($before, TablesSchemaScene::snapshot(), 'the disclosure has its own confirmation');
		$column = $this->client->tool('tables_create_column', $approved + ['confirm_shared' => true])->json();
		Assert::assertSame('observed', $column['status'], json_encode($column, JSON_THROW_ON_ERROR));
		$labels = json_encode(self::reader('GET', "tables/$table/relations")[$column['observed']['id']] ?? null, JSON_THROW_ON_ERROR);
		Assert::assertStringContainsString('Curitiba', $labels);
		Assert::assertStringNotContainsString('Londrina', $labels, 'only what the view shows');
		$this->personalFilterOnARelatedView($target, $view, $label);
		$this->targetChangedDuringARename($table, $column['observed']['id'], $target, $label);
	}

	/** @param int $target Table of the view. @param int $view View that a relation uses. @param int $label Its text column. @return void Its filter stays fixed, and a view that no relation uses takes a personal one. */
	private function personalFilterOnARelatedView(int $target, int $view, int $label): void {
		$person = $this->apply('tables_create_column', ['table_id' => $target, 'title' => 'Responsible', 'type' => 'usergroup', 'subtype' => '',
			'options' => [['name' => 'usergroupSelectUsers', 'value' => true]]])['id'];
		$filter = static fn (int $id, int $column, string $operator, string $value): array => ['table_id' => $target, 'view_id' => $id,
			'patch' => ['filter' => [[['column_id' => $column, 'operator' => $operator, 'value' => $value]]]]];
		foreach ([false, true] as $saved) {
			// The Tables screen may still save it; asking MCP for the same filter is refused like a new one.
			if ($saved) self::owner('PUT', "views/$view", ['data' => ['columnSettings' => [['columnId' => $label, 'order' => 0]],
				'filter' => [[['columnId' => $person, 'operator' => 'contains', 'value' => '@me']]]]]);
			$before = TablesSchemaScene::snapshot();
			$reply = $this->client->tool('tables_update_view', $filter($view, $person, 'contains', '@me'));
			Assert::assertFalse($reply->ok(), $reply->describe());
			Assert::assertStringContainsString('target of a relation', $reply->text());
			Assert::assertSame($before, TablesSchemaScene::snapshot());
		}
		$this->apply('tables_update_view', $filter($view, $label, 'is-equal', 'Londrina'));
		$other = $this->apply('tables_create_view', ['table_id' => $target, 'title' => 'My cities'])['id'];
		$this->apply('tables_update_view', $filter($other, $person, 'contains', '@me'));
	}

	/** @param int $table Source. @param int $column Its relation to a view. @param int $target Table that becomes its target. @param int $label Label column. @return void The rename writes the title only, and the receipt says the relation is another one. */
	private function targetChangedDuringARename(int $table, int $column, int $target, int $label): void {
		$settings = ['relationType' => 'table', 'targetId' => $target, 'labelColumn' => $label];
		$quiet = TablesActor::run(WriteCellScene::OWNER, 'rename', ['table_id' => $table, 'column_id' => $column, 'title' => 'Quiet city'], 'relation-race-actor.php');
		Assert::assertSame([true, 0, false], [$quiet['kept'], $quiet['changes'], isset($quiet['observed']['relationChanged'])], 'the settings of an older version keep their text: ' . $quiet['text']);
		Assert::assertSame('Quiet city', $quiet['observed']['title']);
		foreach (['', null, 7, 'nobody'] as $author) {
			$odd = TablesActor::run(WriteCellScene::OWNER, 'rename', ['table_id' => $table, 'column_id' => $column, 'title' => 'City of ' . json_encode($author, JSON_THROW_ON_ERROR), 'author' => $author], 'relation-race-actor.php');
			Assert::assertSame([true, 'City of ' . json_encode($author, JSON_THROW_ON_ERROR)], [$odd['kept'], $odd['observed']['title']], 'an author that Tables would write otherwise stays as it is: ' . $odd['text']);
			Assert::assertStringContainsString('"targetSetBy": ' . json_encode($author, JSON_THROW_ON_ERROR), $odd['text']);
		}
		$raced = TablesActor::run(WriteCellScene::OWNER, 'rename', ['table_id' => $table, 'column_id' => $column, 'title' => 'Raced city', 'settings' => $settings], 'relation-race-actor.php');
		$stored = array_values(array_filter($this->native->api('GET', "tables/$table/columns"), static fn (array $c): bool => $c['id'] === $column))[0];
		Assert::assertSame(['Raced city', $settings], [$stored['title'], array_intersect_key($stored['customSettings'], $settings)], 'the change of the other person stays');
		Assert::assertStringContainsString("\n", $raced['text'], 'the text of the other change is not written again');
		Assert::assertSame([1, true, $settings], [$raced['changes'], $raced['observed']['relationChanged'] ?? false, array_intersect_key($raced['observed'], $settings)]);
		// The same moment for an author of an older version: the mark of the other change shows that no older text was put back.
		foreach (['', null, 7] as $author) {
			$other = ['labelColumn' => $label, 'targetId' => $target, 'relationType' => 'table', 'targetSetBy' => WriteCellScene::OWNER, 'mark' => json_encode($author, JSON_THROW_ON_ERROR)];
			$odd = TablesActor::run(WriteCellScene::OWNER, 'rename', ['table_id' => $table, 'column_id' => $column, 'title' => 'Raced', 'author' => $author, 'settings' => $other], 'relation-race-actor.php');
			Assert::assertSame([1, $other['mark']], [$odd['changes'], json_decode($odd['text'], true, 512, JSON_THROW_ON_ERROR)['mark'] ?? null], 'the change of the other person stays: ' . $odd['text']);
		}
	}

	/** @param int $table Source. @param int $foreign Table of another account. @param int $label Its label column. @return void A rename keeps a relation whose target is no longer readable, and shows none of its IDs. */
	private function accessLostToTheTarget(int $table, int $foreign, int $label): void {
		$share = self::reader('POST', 'shares', ['nodeId' => $foreign, 'nodeType' => 'table', 'receiver' => WriteCellScene::OWNER, 'receiverType' => 'user', 'permissionRead' => true])['id'];
		$args = ['title' => 'Private relation', 'confirm_shared' => true] + $this->request($table, 'table', $foreign, $label);
		$column = $this->apply('tables_create_column', $args)['id'];
		self::reader('DELETE', "shares/$share");
		$rename = ['table_id' => $table, 'column_id' => $column, 'patch' => ['title' => 'Renamed relation']];
		$plan = $this->client->tool('tables_update_column', $rename);
		Assert::assertTrue($plan->ok(), $plan->describe());
		$observed = $this->apply('tables_update_column', $rename);
		foreach ([$plan->structured()['before'], $plan->structured()['after'], $observed] as $shown) {
			Assert::assertSame('relation', $shown['type']);
			Assert::assertSame([], array_intersect_key($shown, ['relationType' => 1, 'targetId' => 1, 'labelColumn' => 1]));
		}
		$stored = array_values(array_filter($this->native->api('GET', "tables/$table/columns"), static fn (array $c): bool => $c['id'] === $column))[0];
		Assert::assertSame(['Renamed relation', $foreign], [$stored['title'], $stored['customSettings']['targetId']], 'the relation itself stays');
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

	/** @param string $method HTTP method. @param string $path Native path after api/1. @param array<string,mixed> $body Native fields. @return array<string|int,mixed> Native answer to another account. */
	private static function reader(string $method, string $path, array $body = []): array {
		return self::answered(self::status(WriteCellScene::READER, $method, $path, $body));
	}

	/** @param string $method HTTP method. @param string $path Native path after api/1. @param array<string,mixed> $body Native fields. @return array<string|int,mixed> Native answer to the owner of the source. */
	private static function owner(string $method, string $path, array $body = []): array {
		return self::answered(self::status(WriteCellScene::OWNER, $method, $path, $body));
	}

	/** @param array{status:int, body:string} $reply Native reply. @return array<string|int,mixed> Its decoded body, once it succeeded. */
	private static function answered(array $reply): array {
		if ($reply['status'] !== 200) throw new RuntimeException('Tables native call failed: status=' . $reply['status']);
		return json_decode($reply['body'], true, 512, JSON_THROW_ON_ERROR);
	}

	/** @param string $uid Account. @param string $method HTTP method. @param string $path Native path after api/1. @param array<string,mixed> $body Native fields. @return array{status:int, body:string} Native reply. */
	private static function status(string $uid, string $method, string $path, array $body = []): array {
		return Http::request($method, Http::BASE . '/index.php/apps/tables/api/1/' . $path,
			['Authorization: ' . LoginFactory::basic($uid)->authorization(), 'Accept: application/json', 'Content-Type: application/json', 'OCS-APIRequest: true'],
			json_encode((object)$body, JSON_THROW_ON_ERROR));
	}
}
