<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Tables;

use Closure;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Support\{McpClient, OAuthWriteLifecycle};
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** Row create/update with real HTTP OAuth and native REST row/attribution/cell oracles. */
#[Group('tables')]
final class RowsOAuthHttpTest extends OAuthTablesTestCase {
	/** @return void Create and update change one row, preserve another owner, reject foreign columns and a stale plan. */
	public function testOAuthRowsHaveNativeValuesAndAttribution(): void {
		$this->withTables(function (McpClient $client, OAuthTablesFixture $fixture, string $other, Closure $snapshot): void {
			$native = fn (string $method, string $path, array $body = []): array => $fixture->api($this->uid, $method, $path, $body);
			$private = (int)$fixture->api($other, 'POST', 'tables', ['title' => 'Q3 private rows', 'emoji' => null])['id'];
			$foreignColumn = (int)$fixture->api($other, 'POST', "tables/$private/columns", ['title' => 'Private', 'type' => 'text', 'subtype' => 'line', 'mandatory' => false, 'description' => ''])['id'];
			$privateRow = (int)$fixture->api($other, 'POST', "tables/$private/rows", ['data' => [$foreignColumn => 'Q3 private value']])['id'];
			$privateBefore = hash('sha256', json_encode($fixture->api($other, 'GET', "rows/$privateRow"), JSON_THROW_ON_ERROR));
			$table = (int)$native('POST', 'tables', ['title' => 'Q3 row effects', 'emoji' => null])['id'];
			$label = (int)$native('POST', "tables/$table/columns", ['title' => 'Label', 'type' => 'text', 'subtype' => 'line', 'mandatory' => true, 'description' => '', 'textMaxLength' => 50])['id'];
			$amount = (int)$native('POST', "tables/$table/columns", ['title' => 'Amount', 'type' => 'number', 'subtype' => '', 'mandatory' => false, 'description' => '', 'numberDecimals' => 2, 'numberMin' => 0, 'numberMax' => 1000])['id'];
			$keep = (int)$native('POST', "tables/$table/rows", ['data' => [$label => 'Q3 untouched', $amount => 1]])['id'];
			$keepBefore = $native('GET', "rows/$keep");
			$filesBefore = array_slice($snapshot(), 1);
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$made = $flow->confirm('tables_create_row', ['table_id' => $table, 'cells' => [['column_id' => $label, 'value' => 'Q3 created'], ['column_id' => $amount, 'value' => 10.5]]], 'tables', 'create', $snapshot);
			$row = (int)$made->json()['target']['rowId'];
			self::assertEqualsCanonicalizing([$keep, $row], array_column($native('GET', "tables/$table/rows"), 'id'));
			$read = $native('GET', "rows/$row");
			self::assertSame($this->uid, $read['createdBy']);
			$cells = array_column($read['data'], 'value', 'columnId');
			self::assertSame('Q3 created', $cells[$label]);
			self::assertSame(10.5, (float)$cells[$amount]);
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'tables', 'edit', true);
			$before = $snapshot();
			OAuthRefusal::tool($client->tool('tables_update_row', ['table_id' => $private, 'row_id' => $privateRow, 'cells' => [['column_id' => $foreignColumn, 'value' => 'Refused']]]));
			OAuthRefusal::tool($client->tool('tables_update_row', ['table_id' => $table, 'row_id' => $row, 'cells' => [['column_id' => $foreignColumn, 'value' => 'Refused']]]));
			self::assertSame($before, $snapshot());
			$args = ['table_id' => $table, 'row_id' => $row, 'cells' => [['column_id' => $amount, 'value' => 25]]];
			$plan = $client->tool('tables_update_row', $args);
			self::assertTrue($plan->ok(), $plan->describe());
			$native('PUT', "rows/$row", ['viewId' => null, 'data' => [$amount => 12]]);
			$before = $snapshot();
			$stale = $client->tool('tables_update_row', $args + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']]);
			self::assertTrue($stale->structured()['requiresConfirmation'] ?? false, $stale->describe());
			self::assertSame($before, $snapshot());
			$flow->confirm('tables_update_row', $args, 'tables', 'edit', $snapshot);
			$read = $native('GET', "rows/$row");
			self::assertSame([$this->uid, $this->uid], [$read['createdBy'], $read['lastEditBy']]);
			$cells = array_column($read['data'], 'value', 'columnId');
			self::assertSame('Q3 created', $cells[$label]);
			self::assertSame(25.0, (float)$cells[$amount]);
			self::assertSame($keepBefore, $native('GET', "rows/$keep"));
			self::assertSame($privateBefore, hash('sha256', json_encode($fixture->api($other, 'GET', "rows/$privateRow"), JSON_THROW_ON_ERROR)), 'The private control row is unchanged');
			self::assertSame($filesBefore, array_slice($snapshot(), 1));
		});
	}
}
