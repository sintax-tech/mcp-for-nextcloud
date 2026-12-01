<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Notes;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\Db\PolicyStateMapper;
use OCA\Mcp\Modules\Notes\Locating\NotesFolderResolver;
use OCA\Mcp\Tests\Integration\Exclusion\ExclusionTestCase;
use OCA\Mcp\Tests\Integration\Support\Credential;
use OCA\Mcp\Tests\Integration\Support\Http;
use OCP\Files\File;
use OCP\Server;

/** Real policy persistence and Basic/Bearer HTTP prove Notes folder scope and the independent Files D4 path. */
final class NotesFolderScopeTest extends ExclusionTestCase {
	/** @param string $module Family. @param list<string>|null $items Native folder fileIds. @return void */
	private function scope(string $module, ?array $items): void {
		Server::get(PolicyWriter::class)->setResourceScope(Server::get(PolicyStateMapper::class)->state()['revision'],
			'admin', self::ALICE, $module, $items);
	}

	/** @return void Only Notes and Files test restrictions are reset before native fixture cleanup. */
	protected function tearDown(): void {
		try {
			$this->scope('notes', null);
			$this->scope('files', null);
		} finally { parent::tearDown(); }
	}

	/** @return void Selected notes work; excluded reads, plans and effects do not reveal or change anything. */
	public function testSelectedFolderAcrossEveryPublishedBoundary(): void {
		foreach (['read', 'create', 'edit', 'move', 'delete'] as $operation) {
			Server::get(GrantPolicy::class)->setGrant(self::ALICE, 'notes', $operation, true);
		}
		$rootPath = trim(Server::get(NotesFolderResolver::class)->path(self::ALICE), '/');
		$base = trim($rootPath . '/' . $this->run, '/');
		$selected = $this->ensureFolder(self::ALICE, $base . '/selected');
		$other = $this->ensureFolder(self::ALICE, $base . '/other');
		$inside = $selected->newFile('inside.md', 'allowed note');
		$outside = $other->newFile('outside.md', 'hidden note');
		$this->later(fn () => $this->deleteQuietly(self::ALICE, $base));
		$this->scope('notes', [(string)$selected->getId()]);
		foreach (['basic', 'bearer'] as $kind) {
			$client = $this->mcp(self::ALICE, $kind);
			$list = $client->tool('notes_list');
			self::assertTrue($list->ok(), $list->describe());
			self::assertSame([(int)$inside->getId()], array_column($list->json(), 'id'));
			$search = $client->tool('notes_search', ['query' => 'hidden note']);
			self::assertTrue($search->ok(), $search->describe());
			self::assertSame([], $search->json());
			self::assertTrue($client->tool('notes_read', ['id' => (int)$inside->getId()])->ok());
			self::assertTrue($client->tool('notes_read', ['id' => (int)$outside->getId()])->isError());
			$this->assertResource($this->login(self::ALICE, $kind), $inside, false);
			$this->assertResource($this->login(self::ALICE, $kind), $outside, true);
			$denied = ['notes_create' => ['title' => 'new', 'category' => $this->run . '/other/new'],
				'notes_edit' => ['id' => (int)$outside->getId(), 'content' => 'changed'],
				'notes_move' => ['id' => (int)$inside->getId(), 'category' => $this->run . '/other/new'],
				'notes_delete' => ['id' => (int)$outside->getId()]];
			foreach ($denied as $tool => $arguments) {
				foreach ([false, true] as $confirm) {
					$reply = $client->tool($tool, $arguments + ['confirm' => $confirm, 'confirm_shared' => true]);
					self::assertTrue($reply->isError(), $reply->describe());
				}
			}
			self::assertFalse($other->nodeExists('new'));
			self::assertSame('hidden note', $outside->getContent());
			$edit = $client->write('notes_edit', ['id' => (int)$inside->getId(), 'content' => 'edited note']);
			self::assertTrue($edit->ok(), $edit->describe());
			self::assertSame('edited note', $inside->getContent());
			$created = $client->write('notes_create', ['title' => 'fresh-' . $kind, 'content' => 'new body',
				'category' => $this->run . '/selected/new']);
			self::assertTrue($created->ok(), $created->describe());
			$createdId = $created->json()['id'];
			$moved = $client->write('notes_move', ['id' => $createdId, 'category' => $this->run . '/selected']);
			self::assertTrue($moved->ok(), $moved->describe());
			self::assertTrue($selected->nodeExists('fresh-' . $kind . '.md'));
			$deleted = $client->write('notes_delete', ['id' => $createdId]);
			self::assertTrue($deleted->ok(), $deleted->describe());
			self::assertFalse($selected->nodeExists('fresh-' . $kind . '.md'));
			$plan = $client->tool('notes_edit', ['id' => (int)$inside->getId(), 'content' => 'must not write']);
			self::assertTrue($plan->ok(), $plan->describe());
			$this->scope('notes', []);
			self::assertTrue($client->write('notes_edit', ['id' => (int)$inside->getId(), 'content' => 'must not write'])->isError());
			self::assertSame('edited note', $inside->getContent());
			$this->scope('notes', [(string)$selected->getId()]);
		}
		// D4: Notes restrictions do not restrict the independent Files endpoint.
		$outsidePath = '/' . $base . '/other/outside.md';
		self::assertTrue($this->mcp()->tool('files_read', ['path' => $outsidePath])->ok());
		$this->scope('notes', null);
		$this->scope('files', []);
		self::assertTrue($this->mcp()->tool('notes_read', ['id' => (int)$outside->getId()])->ok());
		self::assertTrue($this->mcp()->tool('files_read', ['path' => $outsidePath])->isError());
		$this->scope('notes', []);
		$list = $this->mcp()->tool('notes_list');
		self::assertTrue($list->ok(), $list->describe());
		self::assertSame([], $list->json());
	}

	/** @param Credential $login Actual Basic/Bearer actor. @param File $file Native note. @param bool $denied Expected generic error. @return void */
	private function assertResource(Credential $login, File $file, bool $denied): void {
		$body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/read',
			'params' => ['uri' => 'nc://notes/' . $file->getId()]], JSON_THROW_ON_ERROR);
		$response = Http::request('POST', Http::BASE . '/index.php/apps/mcp/',
			['Authorization: ' . $login->authorization(), 'Content-Type: application/json', 'Accept: application/json, text/event-stream'], $body);
		$decoded = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
		self::assertSame($denied, isset($decoded['error']), $response['body']);
		if ($denied) { self::assertStringNotContainsString('hidden note', $response['body']); }
		else { self::assertSame($file->getContent(), $decoded['result']['contents'][0]['text']); }
	}
}
