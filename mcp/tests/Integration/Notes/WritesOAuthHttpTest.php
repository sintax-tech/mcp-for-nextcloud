<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Notes;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/** Four note writes with a real OAuth consent, native Files readback and native trash restoration. */
#[Group('notes')]
final class WritesOAuthHttpTest extends OAuthAccountTestCase {
	/** Notes app setting chosen only for the two disposable actors. */
	private const FOLDER = 'Q3 Notes';
	/** @var IUser|null Independent note owner, deleted by this scene. */
	private ?IUser $other = null;

	/** @return void The native account deletion retires only this fixture's files, settings and trash. */
	protected function tearDown(): void {
		try {
			$this->other?->delete();
		} finally {
			parent::tearDown();
		}
	}

	/** @return void Create, append, move and trash revalidate grants; stale/foreign writes preserve the native file trees. */
	public function testOAuthNoteLifecyclePreservesTheOtherActorAndRestoresExactBytesFromTrash(): void {
		self::assertTrue(Server::get(IAppManager::class)->isEnabledForUser('notes', $this->user), 'Native Notes app required');
		self::assertTrue(Server::get(IAppManager::class)->isEnabledForUser('files_trashbin', $this->user), 'Native trash required');
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$this->other = Server::get(IUserManager::class)->createUser('mcp-it-q3-note-' . bin2hex(random_bytes(5)), bin2hex(random_bytes(24))) ?: null;
			self::assertInstanceOf(IUser::class, $this->other);
			foreach ([$this->uid, $this->other->getUID()] as $uid) {
				Server::get(IConfig::class)->setUserValue($uid, 'notes', 'settings', json_encode(['notesPath' => self::FOLDER], JSON_THROW_ON_ERROR));
			}
			$roots = Server::get(IRootFolder::class);
			$otherFile = $roots->getUserFolder($this->other->getUID())->newFolder(self::FOLDER)->newFile('foreign.md', 'Foreign note bytes');
			$otherBefore = $this->tree($this->other->getUID());
			$own = $roots->getUserFolder($this->uid);
			$snapshot = fn (): array => [$this->tree($this->uid), $this->tree($this->other->getUID())];
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$created = $flow->confirm('notes_create', ['title' => 'Review', 'category' => 'Inbox', 'content' => "# Q3\nopen\n"], 'notes', 'create', $snapshot);
			$path = self::FOLDER . '/Inbox/Review.md';
			$file = $own->get($path);
			self::assertInstanceOf(File::class, $file);
			$id = (int)$file->getId();
			self::assertSame($id, $created->json()['id']);
			self::assertSame("# Q3\nopen\n", $file->getContent());
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'notes', 'edit', true);
			$before = $snapshot();
			self::assertFalse($client->tool('notes_edit', ['id' => $id, 'content' => 'Refused', 'etag' => 'q3-stale', 'confirm' => true])->ok());
			$foreign = $client->tool('notes_edit', ['id' => (int)$otherFile->getId(), 'content' => 'Refused', 'confirm' => true]);
			self::assertFalse($foreign->ok());
			self::assertStringNotContainsString('Foreign note bytes', $foreign->fingerprint());
			self::assertSame($before, $snapshot());
			$flow->confirm('notes_edit', ['id' => $id, 'append' => 'reviewed', 'etag' => $own->get($path)->getEtag()], 'notes', 'edit', $snapshot);
			$expected = "# Q3\nopen\nreviewed\n";
			self::assertSame($expected, $own->get($path)->getContent());
			$flow->confirm('notes_move', ['id' => $id, 'category' => 'Archive', 'etag' => $own->get($path)->getEtag()], 'notes', 'move', $snapshot);
			self::assertFalse($own->nodeExists($path));
			$path = self::FOLDER . '/Archive/Review.md';
			self::assertSame($id, (int)$own->get($path)->getId());
			self::assertSame($expected, $own->get($path)->getContent());
			$flow->confirm('notes_delete', ['id' => $id, 'etag' => $own->get($path)->getEtag()], 'notes', 'delete', $snapshot);
			self::assertFalse($own->nodeExists($path));
			$this->restore('Review.md');
			self::assertSame($expected, $own->get($path)->getContent(), 'Native trash restoration preserves the note bytes');
			self::assertSame($otherBefore, $this->tree($this->other->getUID()));
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
		}
	}

	/** @param string $uid Fixture actor. @return array<string,array|null> Note and backup subtrees, without creating absent folders. */
	private function tree(string $uid): array {
		$root = Server::get(IRootFolder::class)->getUserFolder($uid);
		$out = [];
		foreach ([self::FOLDER, 'MCP backups'] as $path) {
			$out[$path] = $root->nodeExists($path) ? $this->node($root->get($path)) : null;
		}
		return $out;
	}

	/** @param Node $node Native fixture node. @return array Native identity, bytes or sorted children. */
	private function node(Node $node): array {
		$out = ['id' => (int)$node->getId(), 'name' => $node->getName(), 'etag' => $node->getEtag()];
		if ($node instanceof File) {
			return $out + ['bytes' => $node->getContent()];
		}
		self::assertInstanceOf(Folder::class, $node);
		$children = [];
		foreach ($node->getDirectoryListing() as $child) {
			$children[$child->getName()] = $this->node($child);
		}
		ksort($children);
		return $out + ['children' => $children];
	}

	/** @param string $basename Owned deleted note. @return void Restore once through the native trash service in its owner's session. */
	private function restore(string $basename): void {
		$session = Server::get(IUserSession::class);
		$before = $session->getUser();
		try {
			$session->setUser($this->user);
			\OC_Util::setupFS($this->uid);
			$trash = Server::get('OCA\\Files_Trashbin\\Trash\\ITrashManager');
			$items = array_values(array_filter($trash->listTrashRoot($this->user), static fn ($item): bool => $item->getName() === $basename));
			self::assertCount(1, $items);
			$trash->restoreItem($items[0]);
		} finally {
			$session->setUser($before);
		}
	}
}
