<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Contacts;

use OCA\DAV\CardDAV\CardDavBackend;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Sabre\VObject\Reader;

/** OAuth create/edit/delete with native CardDAV bytes, ETags, preserved vCard fields and mandatory backup. */
#[Group('contacts')]
final class WritesOAuthHttpTest extends OAuthAccountTestCase {
	/** @var list<int> Native address books created only by this scene. */
	private array $books = [];
	/** @var IUser|null Independent native book owner, without an OAuth connection. */
	private ?IUser $other = null;

	/** @return void Retire the owned books natively and delete the disposable accounts and their backup files. */
	protected function tearDown(): void {
		try {
			foreach ($this->books as $book) {
				Server::get(CardDavBackend::class)->deleteAddressBook($book);
			}
		} finally {
			try {
				$this->other?->delete();
			} finally {
				parent::tearDown();
			}
		}
	}

	/** @return void Three writes have pure previews/current grants; foreign/stale writes preserve both native books. */
	public function testOAuthContactLifecycleKeepsForeignCardsAndBacksUpExactDeletedVcard(): void {
		self::assertTrue(Server::get(IAppManager::class)->isEnabledForUser('contacts', $this->user), 'Native Contacts app required; missing app is not OAuth coverage');
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$this->other = Server::get(IUserManager::class)->createUser('mcp-it-q3-contact-' . bin2hex(random_bytes(5)), bin2hex(random_bytes(24))) ?: null;
			self::assertInstanceOf(IUser::class, $this->other);
			[$own, $path] = $this->book($this->uid);
			[$foreign, $foreignPath] = $this->book($this->other->getUID());
			$backend = Server::get(CardDavBackend::class);
			$backend->createCard($foreign, 'foreign.vcf', "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:q3-foreign-" . $this->uid . "\r\nFN:Foreign fixture contact\r\nEND:VCARD\r\n");
			$foreignBefore = $this->native($foreign);
			$snapshot = fn (): array => [$this->native($own), $this->native($foreign), $this->backups()];
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$created = $flow->confirm('contacts_create_contact', ['addressbook' => $path, 'name' => 'Q3 Contact',
				'emails' => ['contact@example.com'], 'note' => 'Q3 preserved note'], 'contacts', 'create', $snapshot);
			$rows = $this->native($own);
			self::assertCount(1, $rows);
			$uri = array_key_first($rows);
			self::assertSame($uri, $created->json()['uri']);
			$card = Reader::read($rows[$uri]['carddata']);
			self::assertSame('Q3 Contact', (string)$card->FN);
			self::assertSame('contact@example.com', (string)$card->EMAIL);
			$card->add('X-Q3-PRESERVE', 'keep');
			$backend->updateCard($own, $uri, $card->serialize());
			$rows = $this->native($own);
			$identity = ['addressbook' => $path, 'uri' => $uri];
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'contacts', 'edit', true);
			$before = $snapshot();
			OAuthRefusal::tool($client->tool('contacts_edit_contact', $identity + ['name' => 'Refused', 'etag' => '"q3-stale"', 'confirm' => true]));
			$refused = $client->tool('contacts_edit_contact', ['addressbook' => $foreignPath, 'uri' => 'foreign.vcf', 'name' => 'Refused', 'confirm' => true]);
			OAuthRefusal::tool($refused);
			self::assertStringNotContainsString('Foreign fixture contact', $refused->fingerprint());
			self::assertSame($before, $snapshot());
			$flow->confirm('contacts_edit_contact', $identity + ['name' => 'Q3 Revised', 'phones' => ['+15550100'], 'etag' => $rows[$uri]['etag']],
				'contacts', 'edit', $snapshot);
			$rows = $this->native($own);
			$card = Reader::read($rows[$uri]['carddata']);
			self::assertSame('Q3 Revised', (string)$card->FN);
			self::assertSame('+15550100', (string)$card->TEL);
			self::assertSame('contact@example.com', (string)$card->EMAIL);
			self::assertSame('Q3 preserved note', (string)$card->NOTE);
			self::assertSame('keep', (string)$card->{'X-Q3-PRESERVE'});
			$bytes = $rows[$uri]['carddata'];
			$deleted = $flow->confirm('contacts_delete_contact', $identity + ['etag' => $rows[$uri]['etag']], 'contacts', 'delete', $snapshot);
			self::assertSame([], $this->native($own));
			self::assertTrue($deleted->json()['deleted']);
			$backup = Server::get(IRootFolder::class)->getUserFolder($this->uid)->get(ltrim($deleted->json()['backupPath'], '/'));
			self::assertInstanceOf(File::class, $backup);
			self::assertSame($bytes, $backup->getContent(), 'Native backup preserves the exact last vCard bytes');
			self::assertSame($foreignBefore, $this->native($foreign));
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
		}
	}

	/** @param string $uid Native fixture owner. @return array{int,string} Native book id and its canonical DAV path. */
	private function book(string $uid): array {
		$uri = 'q3-contacts-' . bin2hex(random_bytes(5));
		$id = (int)Server::get(CardDavBackend::class)->createAddressBook('principals/users/' . $uid, $uri, ['{DAV:}displayname' => $uri]);
		$this->books[] = $id;
		return [$id, '/remote.php/dav/addressbooks/users/' . rawurlencode($uid) . '/' . $uri . '/'];
	}

	/** @param int $id Native fixture book. @return array<string,array> Cards and exact native bytes/ETags, sorted by URI. */
	private function native(int $id): array {
		$backend = Server::get(CardDavBackend::class);
		$rows = [];
		foreach ($backend->getCards($id) as $row) {
			$rows[$row['uri']] = $backend->getCard($id, $row['uri']);
		}
		ksort($rows);
		return $rows;
	}

	/** @return array<string,array> Native backup paths and content hashes; absent folders are never created by the observer. */
	private function backups(): array {
		$root = Server::get(IRootFolder::class)->getUserFolder($this->uid);
		return $root->nodeExists('MCP backups') ? $this->backupChildren($root->get('MCP backups')) : [];
	}

	/** @param Folder $folder Native fixture backup folder. @return array<string,array> Sorted identities, hashes and children. */
	private function backupChildren(Folder $folder): array {
		$out = [];
		foreach ($folder->getDirectoryListing() as $node) {
			$out[$node->getName()] = $node instanceof File
				? ['id' => (int)$node->getId(), 'sha256' => hash('sha256', $node->getContent())]
				: ['id' => (int)$node->getId(), 'children' => $this->backupChildren($node)];
		}
		ksort($out);
		return $out;
	}
}
