<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Files;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\NativeFileTree;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthBatchScopeRefusal;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\Files\IRootFolder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;

/** OAuth batch and inverse preserve native node identities; previews/revocation leave trees and batch rows untouched. */
final class BatchOAuthHttpTest extends OAuthAccountTestCase {
	/** @var IUser|null Disposable foreign batch owner. */
	private ?IUser $other = null;

	/** @return void Remove only the fixture owners' app batch rows, then their native accounts/files. */
	protected function tearDown(): void {
		try {
			foreach (array_filter([$this->uid, $this->other?->getUID()]) as $uid) {
				$query = Server::get(IDBConnection::class)->getQueryBuilder();
				$query->delete('mcp_file_batches')->where($query->expr()->eq('user_id', $query->createNamedParameter($uid)))->executeStatement();
			}
		} finally {
			try {
				$this->other?->delete();
			} finally {
				parent::tearDown();
			}
		}
	}

	/** @return void Two files move and return once; the inverse removes only its own empty directory and refuses a foreign record. */
	public function testOAuthBatchAndUndoHaveSeparateConfirmationsAndNativeReadbacks(): void {
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$this->other = Server::get(IUserManager::class)->createUser('mcp-it-q3-batch-' . bin2hex(random_bytes(5)), bin2hex(random_bytes(24))) ?: null;
			self::assertInstanceOf(IUser::class, $this->other);
			$root = Server::get(IRootFolder::class)->getUserFolder($this->uid);
			$folder = $root->newFolder('q3-batch');
			$a = $folder->newFile('a.txt', 'alpha');
			$b = $folder->newFile('b.txt', 'beta');
			$ids = [(int)$a->getId(), (int)$b->getId()];
			// Seed only this row: BatchStore::insert also sweeps expired records of every owner.
			$db = Server::get(IDBConnection::class);
			$query = $db->getQueryBuilder();
			$query->insert('mcp_file_batches')->values([
				'user_id' => $query->createNamedParameter($this->other->getUID()),
				'created_at' => $query->createNamedParameter(time(), IQueryBuilder::PARAM_INT),
				'moves_json' => $query->createNamedParameter('[]'), 'dirs_json' => $query->createNamedParameter('[]'),
				'undone_at' => $query->createNamedParameter(null, IQueryBuilder::PARAM_NULL),
			])->executeStatement();
			$foreignId = (int)$db->lastInsertId('mcp_file_batches');
			$otherBefore = $this->rows($this->other->getUID());
			$snapshot = fn (): array => [NativeFileTree::read($this->uid), NativeFileTree::read($this->other->getUID()),
				$this->rows($this->uid), $this->rows($this->other->getUID())];
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$arguments = ['mkdirs' => ['/q3-batch/out'], 'moves' => [
				['from' => '/q3-batch/a.txt', 'to' => '/q3-batch/out/a.txt'],
				['from' => '/q3-batch/b.txt', 'to' => '/q3-batch/out/b.txt'],
			]];
			Server::get(GrantPolicy::class)->setGrant($this->uid, 'files', 'move', true);
			OAuthBatchScopeRefusal::move($client, $arguments, $snapshot);
			$moved = $flow->confirm('files_move_batch', $arguments, 'files', 'move', $snapshot);
			$id = $moved->json()['batch_id'];
			self::assertIsInt($id);
			self::assertFalse($root->nodeExists('q3-batch/a.txt'));
			self::assertFalse($root->nodeExists('q3-batch/b.txt'));
			self::assertSame($ids, [(int)$root->get('q3-batch/out/a.txt')->getId(), (int)$root->get('q3-batch/out/b.txt')->getId()]);
			self::assertSame(['alpha', 'beta'], [$root->get('q3-batch/out/a.txt')->getContent(), $root->get('q3-batch/out/b.txt')->getContent()]);
			$record = $this->rows($this->uid);
			self::assertCount(1, $record);
			self::assertSame($id, (int)$record[0]['id']);
			self::assertNull($record[0]['undone_at']);
			Server::get(GrantPolicy::class)->setGrant($this->uid, 'files', 'move', true);
			$before = $snapshot();
			$foreign = $client->tool('files_undo_batch', ['batch_id' => $foreignId, 'confirm' => true]);
			$missing = $client->tool('files_undo_batch', ['batch_id' => 2147483000, 'confirm' => true]);
			OAuthRefusal::tool($foreign);
			self::assertSame($missing->fingerprint(), $foreign->fingerprint());
			self::assertSame($missing->body['error'] ?? null, $foreign->body['error'] ?? null);
			self::assertSame($before, $snapshot());
			OAuthBatchScopeRefusal::undo($client, $id, $root, 'q3-batch/out/a.txt', 'q3-batch/q3-scope-held-a.txt', $snapshot,
				fn (): array => [$this->rows($this->uid), $this->rows($this->other->getUID())]);
			$undone = $flow->confirm('files_undo_batch', ['batch_id' => $id], 'files', 'move', $snapshot);
			self::assertSame(2, $undone->json()['undone']);
			self::assertSame($ids, [(int)$root->get('q3-batch/a.txt')->getId(), (int)$root->get('q3-batch/b.txt')->getId()]);
			self::assertSame(['alpha', 'beta'], [$root->get('q3-batch/a.txt')->getContent(), $root->get('q3-batch/b.txt')->getContent()]);
			self::assertFalse($root->nodeExists('q3-batch/out'), 'Only the directory created by this batch is removed once empty');
			self::assertNotNull($this->rows($this->uid)[0]['undone_at']);
			self::assertSame($otherBefore, $this->rows($this->other->getUID()));
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
		}
	}

	/** @return void Ten moves use one read-only plan and one receipt on the normal OAuth path. */
	public function testLt2MovesTenFilesInTwoCalls(): void {
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$root = Server::get(IRootFolder::class)->getUserFolder($this->uid);
			$source = $root->newFolder('lt2-source');
			$destination = $root->newFolder('lt2-destination');
			$files = $moves = [];
			foreach (range(1, 10) as $index) {
				$name = 'item-' . $index . '.txt';
				$files[$name] = $source->newFile($name, $name)->getId();
				$moves[] = ['from' => '/lt2-source/' . $name, 'to' => '/lt2-destination/' . $name];
			}
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'files', 'read', true);
			$policy->setGrant($this->uid, 'files', 'move', false);
			self::assertNotContains('files_move_batch', $client->listToolNames());
			$guide = $client->tool('mcp_guide', ['module' => 'files']);
			self::assertTrue($guide->ok(), $guide->describe());
			self::assertStringNotContainsString('files_move_batch', json_encode($guide->body, JSON_THROW_ON_ERROR));
			$policy->setGrant($this->uid, 'files', 'move', true);
			self::assertContains('files_move_batch', $client->listToolNames());
			$before = NativeFileTree::read($this->uid);
			$args = ['moves' => $moves];
			$plan = $client->tool('files_move_batch', $args);
			self::assertTrue($plan->structured()['requiresConfirmation'] ?? false, $plan->describe());
			self::assertSame(10, $plan->structured()['summary']['planned']);
			self::assertSame($before, NativeFileTree::read($this->uid));
			self::assertSame([], $this->rows($this->uid));
			$receipt = $client->tool('files_move_batch', $args + ['confirm' => true]);
			self::assertTrue($receipt->ok(), $receipt->describe());
			self::assertCount(10, $receipt->json()['moved']);
			self::assertCount(1, $this->rows($this->uid));
			foreach ($files as $name => $id) {
				self::assertFalse($source->nodeExists($name));
				self::assertSame($id, $destination->get($name)->getId());
				self::assertSame($name, $destination->get($name)->getContent());
			}
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
		}
	}

	/** @param string $uid Fixture owner. @return list<array<string,mixed>> App persistence observed directly, without BatchStore as its own oracle. */
	private function rows(string $uid): array {
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->select('*')->from('mcp_file_batches')->where($query->expr()->eq('user_id', $query->createNamedParameter($uid)))->orderBy('id');
		$result = $query->executeQuery();
		try {
			return $result->fetchAllAssociative();
		} finally {
			$result->closeCursor();
		}
	}
}
