<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Contacts;

use OCA\DAV\CardDAV\CardDavBackend;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Contacts\Importing\ImportLock;
use OCA\Mcp\Modules\Contacts\Integration\DavContactStore;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\McpClient;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCA\Mcp\Tests\Integration\Support\OAuthWriteLifecycle;
use OCA\Mcp\Tests\Integration\Support\OAuthRefusal;
use OCP\App\IAppManager;
use OCP\Config\IUserConfig;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Lock\ILockingProvider;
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

	/** @return void CT-82: typed fields survive the native store, and a move carries the exact card between two native books. */
	public function testOAuthTypedFieldsAndMoveKeepTheNativeCard(): void {
		self::assertTrue(Server::get(IAppManager::class)->isEnabledForUser('contacts', $this->user), 'Native Contacts app required; missing app is not OAuth coverage');
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			[$source, $sourcePath] = $this->book($this->uid);
			[$target, $targetPath] = $this->book($this->uid);
			$snapshot = fn (): array => [$this->native($source), $this->native($target), $this->backups()];
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$address = ['types' => ['home'], 'preferred' => true, 'label' => 'Praia', 'street' => 'Rua B, 20', 'postcode' => '01000-000',
				'city' => 'São Paulo', 'region' => 'SP', 'country' => 'Brasil', 'pobox' => ''];
			$flow->confirm('contacts_create_contact', ['addressbook' => $sourcePath, 'name' => 'CT-82 Contact', 'birthday' => '--02-29',
				'structured_name' => ['family' => 'Contact', 'given' => 'CT-82'], 'addresses' => [$address],
				'emails' => [['value' => 'work@example.com', 'types' => ['work'], 'preferred' => true]], 'phones' => ['+15550100']],
				'contacts', 'create', $snapshot);
			$rows = $this->native($source);
			$uri = (string)array_key_first($rows);
			$card = Reader::read($rows[$uri]['carddata']);
			self::assertSame([], $card->validate(), 'the native parser finds nothing to report');
			self::assertSame(['', '', 'Rua B, 20', 'São Paulo', 'SP', '01000-000', 'Brasil'], $card->ADR->getParts());
			self::assertSame(['1604-02-29', '1604'], [(string)$card->BDAY, (string)$card->BDAY['X-APPLE-OMIT-YEAR']]);
			$identity = ['addressbook' => $sourcePath, 'uri' => $uri];
			$read = $client->tool('contacts_read_contact', $identity)->json();
			self::assertSame('--02-29', $read['birthday']);
			self::assertEquals([$address + ['extended' => '']], $read['addresses']);
			$flow->confirm('contacts_edit_contact', $identity + ['birthday' => '1980-05-17', 'etag' => $rows[$uri]['etag']], 'contacts', 'edit', $snapshot);
			$rows = $this->native($source);
			$bytes = $rows[$uri]['carddata'];
			self::assertSame('1980-05-17', (string)Reader::read($bytes)->BDAY);
			$this->assertPartialEditKeepsLists($flow, $source, $sourcePath, $snapshot);
			Server::get(GrantPolicy::class)->setGrant($this->uid, 'contacts', 'create', true);
			$moved = $flow->confirm('contacts_move_contact', $identity + ['target_addressbook' => $targetPath, 'etag' => $rows[$uri]['etag']],
				'contacts', 'edit', $snapshot)->json();
			self::assertTrue($moved['moved']);
			self::assertFalse($moved['in_both_addressbooks']);
			self::assertSame(['lists.vcf'], array_keys($this->native($source)));
			self::assertSame('moved', $moved['outcome']);
			$arrived = $this->native($target);
			self::assertSame([$moved['uri']], array_keys($arrived));
			self::assertSame($bytes, $arrived[$moved['uri']]['carddata'], 'the card and its UID arrive unchanged');
			self::assertSame($arrived[$moved['uri']]['etag'], $moved['etag']);
			$backup = Server::get(IRootFolder::class)->getUserFolder($this->uid)->get(ltrim($moved['backupPath'], '/'));
			self::assertInstanceOf(File::class, $backup);
			self::assertSame($bytes, $backup->getContent());
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
		}
	}

	/** @return void CT-84: an exported book comes back card by card with the exact native bytes, and an import over a contact keeps its backup. */
	public function testOAuthExportAndImportKeepTheNativeCards(): void {
		self::assertTrue(Server::get(IAppManager::class)->isEnabledForUser('contacts', $this->user), 'Native Contacts app required; missing app is not OAuth coverage');
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			[$source, $sourcePath] = $this->book($this->uid);
			[$target, $targetPath] = $this->book($this->uid);
			$cards = [
				'3f2c8b1e-7a4d-4e9b-9c55-0d1f6a7b8c92' => "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:3f2c8b1e-7a4d-4e9b-9c55-0d1f6a7b8c92\r\nFN:CT-84 Ána\r\nN:Dias;Ána;;;\r\n"
					. "item1.TEL;TYPE=CELL:+15550100\r\nitem1.X-ABLabel:Praia\r\nX-CT84;X-P=1:keep\r\nEND:VCARD\r\n",
				'9d41e7c3-52ab-4f60-8e17-b3c9d2a46f58' => "BEGIN:VCARD\r\nVERSION:4.0\r\nUID:9d41e7c3-52ab-4f60-8e17-b3c9d2a46f58\r\nFN:CT-84 Bia\r\nN:Lima,Souza;Bia;;;\r\nEND:VCARD\r\n",
			];
			$backend = Server::get(CardDavBackend::class);
			foreach ($cards as $uid => $card) {
				$backend->createCard($source, $uid . '.vcf', $card);
			}
			$config = Server::get(IConfig::class);
			$config->setSystemValue('carddav_sync_request_truncation', 1);
			try {
				self::assertEqualsCanonicalizing(array_keys($this->native($source)), Server::get(DavContactStore::class)->uris($source), 'the native listing is read page by page');
			} finally {
				$config->deleteSystemValue('carddav_sync_request_truncation');
			}
			$export = $client->tool('contacts_export_address_book', ['addressbook' => $sourcePath]);
			self::assertTrue($export->ok(), $export->describe());
			$content = $export->body['result']['content'];
			self::assertSame(2, json_decode($content[0]['text'], true, 512, JSON_THROW_ON_ERROR)['contacts']);
			$file = (string)base64_decode($content[1]['resource']['blob'], true);
			preg_match_all('/BEGIN:VCARD.*?END:VCARD\r\n/s', $file, $exported);
			self::assertEqualsCanonicalizing(array_values($cards), $exported[0]);

			$snapshot = fn (): array => [$this->native($source), $this->native($target), $this->backups()];
			$flow = new OAuthWriteLifecycle($this->uid, $client);
			$this->assertAUidIsUniqueAcrossBooks($client, $sourcePath, $targetPath, $cards, $snapshot);
			foreach (array_keys($cards) as $uid) {
				$backend->deleteCard($source, $uid . '.vcf');
			}
			$this->assertTheNativeLockStopsAnImport($client, $targetPath, (string)array_key_first($cards), reset($cards), $snapshot);
			foreach ($exported[0] as $card) {
				$receipt = $flow->confirm('contacts_import_contact', ['addressbook' => $targetPath, 'vcard' => $card], 'contacts', 'create', $snapshot)->json();
				self::assertSame(['create', 'imported'], [$receipt['import'], $receipt['outcome']]);
			}
			$stored = $this->native($target);
			self::assertEqualsCanonicalizing(array_values($cards), array_column($stored, 'carddata'));

			$uid = (string)array_key_first($cards);
			$uri = (string)array_search($cards[$uid], array_map(static fn (array $row): string => $row['carddata'], $stored), true);
			$new = str_replace("X-CT84;X-P=1:keep\r\n", "NOTE:CT-84 revised\r\n", $cards[$uid]);
			$receipt = $flow->confirm('contacts_import_contact', ['addressbook' => $targetPath, 'vcard' => $new, 'id' => $uid,
				'etag' => $stored[$uri]['etag']], 'contacts', 'edit', $snapshot)->json();
			self::assertSame(['update', 'imported'], [$receipt['import'], $receipt['outcome']]);
			self::assertSame($new, $this->native($target)[$uri]['carddata']);
			$backup = Server::get(IRootFolder::class)->getUserFolder($this->uid)->get(ltrim($receipt['backupPath'], '/'));
			self::assertInstanceOf(File::class, $backup);
			self::assertSame($cards[$uid], $backup->getContent());

			Server::get(GrantPolicy::class)->setGrant($this->uid, 'contacts', 'create', true);
			$before = $snapshot();
			foreach ([$new . $new, str_replace('END:VCARD', '', $new), str_replace($uid, '12345678', $new)] as $refused) {
				OAuthRefusal::tool($client->tool('contacts_import_contact', ['addressbook' => $targetPath, 'vcard' => $refused, 'confirm' => true]));
			}
			self::assertSame($before, $snapshot());
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
		}
	}

	/** @return void CT-8X: the native phone service answers in E.164, with the region of the call, of the user and of the server. */
	public function testOAuthPhoneNumbersUseTheNativeService(): void {
		self::assertTrue(Server::get(IAppManager::class)->isEnabledForUser('contacts', $this->user), 'Native Contacts app required; missing app is not OAuth coverage');
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$config = Server::get(IConfig::class);
		$region = $config->getSystemValue('default_phone_region', null);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$config->deleteSystemValue('default_phone_region');
			$national = ['phone' => '(11) 98765-4321'];
			$answer = static fn (array $arguments): array => array_values(array_intersect_key($client->tool('contacts_format_phone', $arguments)->json(),
				['e164' => 0, 'region' => 0, 'region_source' => 0]));
			OAuthRefusal::toolText($client->tool('contacts_format_phone', $national), '(11) 98765-4321');
			self::assertSame(['+5511987654321', 'BR', 'argument'], $answer($national + ['region' => 'br']));
			self::assertSame(['+493012345678', null, null], $answer(['phone' => '+49 (30) 1234-5678']));
			$config->setSystemValue('default_phone_region', 'BR');
			self::assertSame(['+5511987654321', 'BR', 'server'], $answer($national));
			Server::get(IUserConfig::class)->setValueString($this->uid, 'core', 'locale', 'de_DE');
			self::assertSame(['+493012345678', 'DE', 'profile'], $answer(['phone' => '030 12345678']));
			foreach ([['phone' => '123', 'region' => 'BR'], ['phone' => '+999 1'], $national + ['region' => 'ZZ']] as $refused) {
				OAuthRefusal::tool($client->tool('contacts_format_phone', $refused));
			}
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$region === null ? $config->deleteSystemValue('default_phone_region') : $config->setSystemValue('default_phone_region', $region);
			$session->close($failure);
		}
	}

	/**
	 * A card whose UID another address book of the user has is refused, before and after a confirm, with nothing written.
	 *
	 * @param McpClient $client connected actor
	 * @param string $sourcePath book that has the cards
	 * @param string $targetPath book of the import
	 * @param array<string, string> $cards the cards by UID
	 * @param \Closure():mixed $snapshot native state of the scene
	 * @return void
	 */
	private function assertAUidIsUniqueAcrossBooks(McpClient $client, string $sourcePath, string $targetPath, array $cards, \Closure $snapshot): void {
		$grants = Server::get(GrantPolicy::class);
		$grants->setGrant($this->uid, 'contacts', 'create', true);
		$before = $snapshot();
		foreach ($cards as $uid => $card) {
			foreach ([[], ['confirm' => true]] as $confirm) {
				$reply = $client->tool('contacts_import_contact', ['addressbook' => $targetPath, 'vcard' => $card] + $confirm);
				OAuthRefusal::toolText($reply, '“' . basename($sourcePath) . '”');
				self::assertStringContainsString($uid, $reply->text());
				self::assertStringNotContainsString('CT-84', $reply->text(), 'nothing of the other contact is shown');
			}
		}
		$grants->setGrant($this->uid, 'contacts', 'read', false);
		$reply = $client->tool('contacts_import_contact', ['addressbook' => $targetPath, 'vcard' => reset($cards)]);
		OAuthRefusal::toolText($reply, 'its UID is already in use');
		self::assertStringNotContainsString(basename($sourcePath), $reply->text(), 'without the read grant the address book is not named');
		$grants->setGrant($this->uid, 'contacts', 'read', true);
		self::assertSame($before, $snapshot());
		$grants->setGrant($this->uid, 'contacts', 'create', false);
	}

	/**
	 * Holds the native lock of the UID in this process, as another import would, while the server receives the confirmed call.
	 *
	 * @param McpClient $client authorized client
	 * @param string $targetPath destination address book
	 * @param string $uid UID of the card
	 * @param string $card card no address book has
	 * @param \Closure(): array $snapshot native state that must not change
	 * @return void
	 */
	private function assertTheNativeLockStopsAnImport(McpClient $client, string $targetPath, string $uid, string $card, \Closure $snapshot): void {
		$grants = Server::get(GrantPolicy::class);
		$grants->setGrant($this->uid, 'contacts', 'create', true);
		$before = $snapshot();
		$call = ['addressbook' => $targetPath, 'vcard' => $card];
		$plan = $client->tool('contacts_import_contact', $call);
		self::assertTrue($plan->ok(), $plan->describe());
		$state = json_decode($plan->text(), true, 512, JSON_THROW_ON_ERROR)['plan_state'];
		$locks = Server::get(ILockingProvider::class);
		$locks->acquireLock(ImportLock::key($uid), ILockingProvider::LOCK_EXCLUSIVE);
		try {
			OAuthRefusal::toolText($client->tool('contacts_import_contact', $call + ['confirm' => true, 'plan_state' => $state]), 'in progress');
		} finally {
			$locks->releaseLock(ImportLock::key($uid), ILockingProvider::LOCK_EXCLUSIVE);
		}
		self::assertSame($before, $snapshot());
		$grants->setGrant($this->uid, 'contacts', 'create', false);
	}

	/**
	 * A vCard 4.0 of another client, whose N and ADR components hold several values, keeps them through a partial edit.
	 *
	 * @param OAuthWriteLifecycle $flow confirmed calls of the actor
	 * @param int $book native fixture book
	 * @param string $path its DAV path
	 * @param \Closure():mixed $snapshot native state of the scene
	 * @return void
	 */
	private function assertPartialEditKeepsLists(OAuthWriteLifecycle $flow, int $book, string $path, \Closure $snapshot): void {
		Server::get(CardDavBackend::class)->createCard($book, 'lists.vcf', "BEGIN:VCARD\r\nVERSION:4.0\r\nUID:lists-" . $this->uid
			. "\r\nFN:Ana\r\nN:Dias,Silva;Ana;;;\r\nADR:;;Rua A,Rua B\\, 2;Cidade;;;\r\nEND:VCARD\r\n");
		$flow->confirm('contacts_edit_contact', ['addressbook' => $path, 'uri' => 'lists.vcf', 'structured_name' => ['given' => 'Bia'],
			'birthday' => '--12-25'], 'contacts', 'edit', $snapshot);
		$stored = $this->native($book)['lists.vcf']['carddata'];
		foreach (['N:Dias,Silva;Bia;;;', 'ADR:;;Rua A,Rua B\\, 2;Cidade;;;', 'BDAY:--1225'] as $line) {
			self::assertStringContainsString("\r\n" . $line . "\r\n", $stored);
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
