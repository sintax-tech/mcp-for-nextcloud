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

/** Eight schema/share writes with actual HTTP OAuth, native REST readback and independent owner controls. */
#[Group('tables')]
final class SchemaOAuthHttpTest extends OAuthTablesTestCase {
	/** @return void Each write gets its own denied/preview/revoked/fresh-plan/confirmed cycle, verified against the native app. */
	public function testOAuthSchemaAndSharesPreserveRowsAndPrivateTables(): void {
		$this->withTables(function (McpClient $client, OAuthTablesFixture $fixture, string $other, Closure $snapshot): void {
			$native = fn (string $method, string $path, array $body = []): array => $fixture->api($this->uid, $method, $path, $body);
			$private = (int)$fixture->api($other, 'POST', 'tables', ['title' => 'Q3 private control', 'emoji' => null])['id'];
			$privateBefore = hash('sha256', json_encode($fixture->api($other, 'GET', "tables/$private"), JSON_THROW_ON_ERROR));
			$filesBefore = array_slice($snapshot(), 1);
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$table = $flow->confirm('tables_create_table', ['title' => 'Q3 OAuth table'], 'tables', 'schema', $snapshot)->json()['observed']['id'];
			self::assertSame([(int)$table], $fixture->ids($this->uid));
			self::assertSame('Q3 OAuth table', $native('GET', "tables/$table")['title']);
			self::assertSame([], $native('GET', "tables/$table/columns"));
			$flow->confirm('tables_update_table', ['table_id' => $table, 'patch' => ['title' => 'Q3 renamed', 'description' => 'Q3 description', 'emoji' => '📋']], 'tables', 'schema', $snapshot);
			$read = $native('GET', "tables/$table");
			self::assertSame(['Q3 renamed', 'Q3 description', '📋', $this->uid], [$read['title'], $read['description'], $read['emoji'], $read['ownership']]);
			$column = $flow->confirm('tables_create_column', ['table_id' => $table, 'title' => 'Label', 'type' => 'text', 'subtype' => 'line',
				'mandatory' => true, 'options' => [['name' => 'textMaxLength', 'value' => 50]]], 'tables', 'schema', $snapshot)->json()['observed']['id'];
			$amount = (int)$native('POST', "tables/$table/columns", ['title' => 'Amount', 'type' => 'number', 'subtype' => '', 'mandatory' => false, 'description' => '', 'numberDecimals' => 2])['id'];
			self::assertSame([(int)$column, $amount], array_column($native('GET', "tables/$table/columns"), 'id'));
			$flow->confirm('tables_update_column', ['table_id' => $table, 'column_id' => $column, 'patch' => ['description' => 'Q3 preserved type',
				'options' => [['name' => 'textMaxLength', 'value' => 80]]]], 'tables', 'schema', $snapshot);
			$read = $native('GET', "columns/$column");
			self::assertSame(['Label', 'text', 'line', true, 'Q3 preserved type', 80], [$read['title'], $read['type'], $read['subtype'], $read['mandatory'], $read['description'], $read['textMaxLength']]);
			$row = (int)$native('POST', "tables/$table/rows", ['data' => [$column => 'Q3 keep', $amount => 12]])['id'];
			$rowsBefore = $native('GET', "tables/$table/rows");
			$view = $flow->confirm('tables_create_view', ['table_id' => $table, 'title' => 'Q3 view'], 'tables', 'schema', $snapshot)->json()['observed']['id'];
			self::assertSame([(int)$view], array_column($native('GET', "tables/$table/views"), 'id'));
			$flow->confirm('tables_update_view', ['table_id' => $table, 'view_id' => $view, 'patch' => ['title' => 'Q3 filtered view', 'columns' => [$column, $amount],
				'filter' => [[['column_id' => $column, 'operator' => 'contains', 'value' => 'Q3']]], 'sort' => [['column_id' => $amount, 'mode' => 'DESC']]]], 'tables', 'schema', $snapshot);
			$read = $native('GET', "views/$view");
			self::assertSame('Q3 filtered view', $read['title']);
			self::assertSame([$column, $amount], array_column($read['columnSettings'], 'columnId'));
			self::assertSame([[['columnId' => $column, 'operator' => 'contains', 'value' => 'Q3']]], $read['filter']);
			self::assertSame([['columnId' => $amount, 'mode' => 'DESC']], $read['sort']);
			self::assertSame([$row], array_column($native('GET', "views/$view/rows"), 'id'));
			self::assertSame($rowsBefore, $native('GET', "tables/$table/rows"), 'View edits preserve every native row and cell');
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'tables', 'schema', true);
			$before = $snapshot();
			OAuthRefusal::tool($client->tool('tables_update_table', ['table_id' => $private, 'patch' => ['title' => 'Refused']]));
			self::assertSame($before, $snapshot());
			// Native concurrent edit invalidates a preview; submitting it is a deliberate refusal proof, never an effect retry.
			$args = ['table_id' => $table, 'patch' => ['description' => 'Stale effect must not run']];
			$plan = $client->tool('tables_update_table', $args);
			self::assertTrue($plan->ok(), $plan->describe());
			$native('PUT', "tables/$table", ['title' => 'Q3 concurrent native title']);
			$before = $snapshot();
			$stale = $client->tool('tables_update_table', $args + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']]);
			self::assertTrue($stale->structured()['requiresConfirmation'] ?? false, $stale->describe());
			self::assertSame($before, $snapshot());
			$permissions = ['read' => true, 'create' => false, 'update' => false, 'delete' => false, 'manage' => false];
			foreach (['table' => $table, 'view' => $view] as $kind => $id) {
				$args = ['node_type' => $kind, 'node_id' => $id, 'recipient' => ['type' => 'user', 'id' => $other], 'permissions' => $permissions];
				$share = $flow->confirm('tables_share_node', $args, 'tables', 'share', $snapshot)->json()['observed']['id'];
				$shares = $native('GET', "{$kind}s/$id/shares");
				self::assertSame([(int)$share], array_column($shares, 'id'));
				self::assertSame($other, $shares[0]['receiver']);
				foreach ($permissions as $permission => $expected) { self::assertSame($expected, (bool)$shares[0]['permission' . ucfirst($permission)]); }
				self::assertSame((int)$id, $fixture->api($other, 'GET', "{$kind}s/$id")['id']);
				$flow->confirm('tables_unshare_node', ['node_type' => $kind, 'node_id' => $id, 'share_id' => $share], 'tables', 'share', $snapshot);
				self::assertSame([], $native('GET', "{$kind}s/$id/shares"));
			}
			self::assertSame($rowsBefore, $native('GET', "tables/$table/rows"));
			self::assertSame($privateBefore, hash('sha256', json_encode($fixture->api($other, 'GET', "tables/$private"), JSON_THROW_ON_ERROR)), 'The private control table is unchanged');
			self::assertSame($filesBefore, array_slice($snapshot(), 1));
		});
	}
}
