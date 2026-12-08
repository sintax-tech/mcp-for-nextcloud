<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Db;

use OCA\Mcp\Db\IdentityKey;
use OCA\Mcp\Db\ResourceScopeMapper;
use OCA\Mcp\Migration\Version001100Date20261015020000;
use OCA\Mcp\Tests\Unit\SqliteDatabase;
use OCP\IDBConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * SC-0: scopes saved by releases 1.1–1.4 keep their meaning without any migration. The rows are written here as raw
 * SQL in the shape those releases stored (user digest, module, sha256(module NUL id), decimal id), never through the
 * current mapper, so a change of digest, order or validation would show as a different read.
 */
final class ResourceScopeLegacyRowsTest extends TestCase {
	private SqliteDatabase $database;
	private IDBConnection $db;
	private ResourceScopeMapper $scopes;

	protected function setUp(): void {
		$this->database = new SqliteDatabase($this, [new Version001100Date20261015020000()]);
		$this->db = $this->database->connection();
		$this->scopes = new ResourceScopeMapper($this->db);
	}

	/** Writes one mode and its items exactly as the 1.1 mapper stored them: sha256 of "user\0uid" and of "module\0id". */
	private function legacy(string $uid, string $module, string $policyRev, array $ids): void {
		$userKey = hash('sha256', "user\0" . $uid);
		$this->database->dbal->insert(ResourceScopeMapper::MODES_TABLE, ['user_key' => $userKey, 'module' => $module, 'user_id' => $uid, 'policy_rev' => $policyRev]);
		foreach ($ids as $id) {
			$this->database->dbal->insert(ResourceScopeMapper::ITEMS_TABLE, [
				'user_key' => $userKey, 'module' => $module, 'resource_key' => hash('sha256', $module . "\0" . $id), 'resource_id' => $id,
			]);
		}
	}

	/** @return list<array<string, mixed>> */
	private function rows(string $table): array {
		return $this->database->dbal->fetchAllAssociative('SELECT * FROM ' . $table . ' ORDER BY 1, 2, 3');
	}

	public function testScopesSavedBeforeReadWithTheSameModulesItemsOrderAndRevision(): void {
		$this->legacy('alice', 'files', '12', ['120', '9', '45']);
		$this->legacy('alice', 'calendar', '12', ['11']);
		$this->legacy('alice', 'tasks', '13', []);
		$this->legacy('bob', 'files', '9223372036854775807', ['9223372036854775807']);

		$this->assertSame([
			'calendar' => ['policyRev' => '12', 'items' => ['11']],
			'files' => ['policyRev' => '12', 'items' => ['9', '45', '120']],
			'tasks' => ['policyRev' => '13', 'items' => []],
		], $this->scopes->forUser('alice'));
		$this->assertSame(['policyRev' => '9223372036854775807', 'items' => ['9223372036854775807']], $this->scopes->forModule('bob', 'files'));
		$this->assertNull($this->scopes->forModule('bob', 'calendar'));
		$this->assertSame(['alice' => ['calendar' => 1, 'files' => 3, 'tasks' => 0], 'bob' => ['files' => 1]], $this->scopes->counts(['alice', 'bob']));
	}

	/** SC-DK: a Deck board scope uses the very same rows and digest, with the board id as resource id. */
	public function testADeckBoardScopeIsStoredInTheSameShape(): void {
		$this->legacy('alice', 'deck', '21', ['120', '9']);
		$this->assertSame(['policyRev' => '21', 'items' => ['9', '120']], $this->scopes->forModule('alice', 'deck'));
		$this->db->beginTransaction();
		$this->scopes->replace('alice', 'deck', ['9', '120'], '22');
		$this->db->commit();
		$this->assertSame(hash('sha256', "deck\0" . '9'), IdentityKey::resource('deck', '9'));
		$this->assertSame(['policyRev' => '22', 'items' => ['9', '120']], $this->scopes->forModule('alice', 'deck'));
	}

	public function testANewSaveOverALegacyScopeWritesTheSameRowShape(): void {
		$this->legacy('alice', 'files', '3', ['45', '9']);
		$legacy = $this->rows(ResourceScopeMapper::ITEMS_TABLE);

		$this->db->beginTransaction();
		$this->scopes->replace('alice', 'files', ['9', '45'], '4');
		$this->db->commit();

		$this->assertSame($legacy, $this->rows(ResourceScopeMapper::ITEMS_TABLE));
		$this->assertSame(IdentityKey::resource('files', '9'), hash('sha256', "files\0" . '9'));
		$this->assertSame(['policyRev' => '4', 'items' => ['9', '45']], $this->scopes->forModule('alice', 'files'));
	}

	public function testTheLegacyAccountCleanupStillRemovesOnlyScopesUpToTheRevision(): void {
		$this->legacy('alice', 'files', '5', ['9']);
		$this->legacy('alice', 'calendar', '8', ['11']);

		$this->db->beginTransaction();
		$removed = $this->scopes->removeUpTo('alice', '6');
		$this->db->commit();

		$this->assertSame(['files'], $removed);
		$this->assertSame(['calendar' => ['policyRev' => '8', 'items' => ['11']]], $this->scopes->forUser('alice'));
	}

	/** @return array<string, array{string, string}> shapes of other families, stored with a matching digest */
	public static function foreignShapes(): array {
		$cases = [];
		foreach (['files', 'calendar', 'tasks', 'deck', 'notes'] as $module) {
			foreach (['calendar subscription key' => 'subscription:5', 'talk token' => 'abc123de', 'composite' => '1:2', 'leading zero' => '05', 'zero' => '0'] as $name => $id) {
				$cases["$module $name"] = [$module, $id];
			}
		}
		return $cases;
	}

	/** A row of another identity shape fails the whole read even when its digest matches: never narrowed or widened. */
	#[DataProvider('foreignShapes')]
	public function testAnIdOfAnotherShapeFailsTheWholeReadAndTheReplace(string $module, string $id): void {
		$this->legacy('alice', $module, '1', ['7', $id]);
		$before = $this->rows(ResourceScopeMapper::ITEMS_TABLE);

		try {
			$this->scopes->forUser('alice');
			$this->fail('Foreign shape accepted');
		} catch (\UnexpectedValueException $e) {
			$this->assertSame('Invalid stored resource scope', $e->getMessage());
		}
		try {
			$this->db->beginTransaction();
			$this->scopes->replace('alice', $module, ['7'], '2');
			$this->db->commit();
			$this->fail('Replace over a foreign shape accepted');
		} catch (\UnexpectedValueException) {
			$this->db->rollBack();
		}
		$this->assertSame($before, $this->rows(ResourceScopeMapper::ITEMS_TABLE));
	}

	/** @return array<string, array{string, string}> */
	public static function foreignCommands(): array {
		return ['subscription' => ['calendar', 'subscription:5'], 'token' => ['files', 'abc123de'], 'composite' => ['tasks', '1:2']];
	}

	#[DataProvider('foreignCommands')]
	public function testAnIdOfAnotherShapeIsNeverSaved(string $module, string $id): void {
		$this->db->beginTransaction();
		try {
			$this->scopes->replace('alice', $module, [$id], '1');
			$this->fail('Foreign shape saved');
		} catch (\InvalidArgumentException) {
		} finally {
			$this->db->rollBack();
		}
		$this->assertSame([], $this->rows(ResourceScopeMapper::MODES_TABLE));
	}
}
