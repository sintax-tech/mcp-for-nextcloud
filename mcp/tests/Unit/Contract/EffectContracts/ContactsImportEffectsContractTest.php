<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use DateTimeImmutable;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Platform\Backups\BackupLocation;
use OCA\Mcp\Tests\Unit\Contract\Oracle\CriticalFlow;
use OCA\Mcp\Tests\Unit\Contract\Oracle\EffectsGate;
use OCA\Mcp\Tests\Unit\Contract\Oracle\FlowRunner;
use OCA\Mcp\Tests\Unit\Service\BackupDocumentFixture;
use OCA\Mcp\Tests\Unit\Tools\FakeTree;
use OCA\Mcp\Tests\Unit\Tools\FakeUsers;
use OCA\Mcp\Tests\Unit\Tools\Tasks\IneffectiveLocks;
use OCA\Mcp\Tests\Unit\Tools\Contacts\ContactsTestModule;
use OCA\Mcp\Modules\Contacts\Planning\AddressBookShareNotice;
use OCA\Mcp\Modules\Contacts\Locating\ContactAccess;
use OCA\Mcp\Modules\Contacts\Backup\ContactBackup;
use OCA\Mcp\Modules\Contacts\Cards\ContactCard;
use OCA\Mcp\Modules\Contacts\ContactsModule;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Contacts\IManager;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IGroupManager;
use PHPUnit\Framework\TestCase;

/**
 * Effect contract of importing one vCard (CT-84), frozen through the endpoint: the in-memory address book and the CardDAV
 * requests it received, plus the mandatory vCard backup saved in the Files of alice before a contact is replaced (a fake
 * file tree, with a frozen clock). The random suffix of the backup is replaced in the transcript only.
 */
final class ContactsImportEffectsContractTest extends TestCase {
	/** Principal of the account every call is made for. */
	private const ALICE = 'principals/users/alice';
	/** Path of the address book of alice the flow imports into. */
	private const BOOK = '/remote.php/dav/addressbooks/users/alice/personal/';
	/** The moment of every request, in UTC. */
	private const NOW = '2026-03-10T12:00:00Z';
	/** Shape of a backup file name: contact, local stamp of {@see self::NOW} in São Paulo, 64 random bits. */
	private const BACKUP_NAME = '/^Maria (?:Souza|Lima)\.20260310-090000-([0-9a-f]{16})\.vcf$/';

	/** UIDs of the contacts a creation imports, in order. */
	private const UIDS = ['3f2c8b1e-7a4d-4e9b-9c55-0d1f6a7b8c92', '9d41e7c3-52ab-4f60-8e17-b3c9d2a46f58'];

	private MemoryContacts $contacts;
	private FakeTree $files;
	private EffectsGate $gate;

	/** @return void builds the address book with one contact, the Files of alice and the endpoint */
	protected function setUp(): void {
		$this->contacts = (new MemoryContacts())->addBook(1, 'personal', 'Contatos', self::ALICE);
		$this->contacts->plant(1, 'c1.vcf', self::card('c1', 'Maria Souza', 'Souza;Maria;;;'));
		$this->files = new FakeTree($this);
		$this->gate = new EffectsGate($this);
		$this->gate->data()->user[EffectsGate::USER]['core']['timezone'] = 'America/Sao_Paulo';
		$this->gate->serve(fn (): array => [$this->module()]);
	}

	/** @return ContactsModule the module of one request, every collaborator present as the container autowires it */
	private function module(): ContactsModule {
		$users = FakeUsers::manager($this, ['alice' => 'Alice', 'bob' => 'Bob']);
		$catalog = $this->createMock(IManager::class);
		$catalog->method('getUserAddressBooks')->willReturn([]);
		$roots = $this->createMock(IRootFolder::class);
		$roots->method('getUserFolder')->willReturnCallback(fn () => $this->files->rootFolder());
		$time = $this->createMock(ITimeFactory::class);
		$time->method('now')->willReturnCallback(static fn (): DateTimeImmutable => new DateTimeImmutable(self::NOW));
		$location = new BackupLocation(BackupDocumentFixture::fromConfig($this, $this->gate->data()->appConfig($this)));
		return ContactsTestModule::build(new ContactAccess($this->contacts), $this->contacts, $this->contacts, new ContactCard(),
			new AddressBookShareNotice($users),
			new ContactBackup($roots, $time, $this->gate->config(), new IneffectiveLocks(), $location),
			ContactsTestModule::system($catalog, $this->createMock(IAppConfig::class), $this->createMock(IGroupManager::class), $users),
			new PlanState($this->gate->config()), $this->gate->policy());
	}

	/** @return void an existing UID: plan, strict confirm, a changed plan, then backup and conditional replacement, and every refusal */
	public function testReplacingAContactAfterItsBackup(): void {
		$this->gate->grant('contacts', 'create', false);
		$new = self::card('c1', 'Maria Lima', 'Lima;Maria;;;');
		$flow = $this->flow('import-contact-update', 'edit', static fn (): string => $new)
			->normalizing(fn (): array => $this->backupSuffixes());
		(new FlowRunner($this, $this->gate, 'contacts'))->run($flow);

		self::assertSame(['update personal/c1.vcf'], $this->contacts->log);
		self::assertSame($new, $this->contacts->cards[1]['c1.vcf']['data'], 'the card is stored as sent');
		self::assertSame([self::card('c1', 'Maria Souza', 'Souza;Maria;;;')], array_column($this->backups(), 'vcard'), 'exactly one backup, of the whole old card');
	}

	/** @return void the grant of one kind of import never carries out the other, even confirmed */
	public function testTheOtherGrantIsNotEnough(): void {
		foreach (['edit' => 'c1', 'create' => self::UIDS[0]] as $missing => $uid) {
			$arguments = ['addressbook' => self::BOOK, 'vcard' => self::card($uid, 'Ana', ';Ana;;;')];
			$plan = $this->gate->call('contacts_import_contact', $arguments)['body']->result->structuredContent;
			$this->gate->grant('contacts', $missing, false);
			$before = $this->state();
			$body = $this->gate->call('contacts_import_contact', $arguments + ['confirm' => true] + array_filter(['etag' => $plan->etag, 'plan_state' => $plan->plan_state]))['body'];
			self::assertTrue($body->result->isError ?? false, json_encode($body));
			self::assertEquals($before, $this->state());
			$this->gate->grant('contacts', $missing, true);
		}
	}

	/** @return void a new UID: the same checks, with the create grant and without a backup */
	public function testCreatingAContact(): void {
		$this->gate->grant('contacts', 'edit', false);
		// After the import each refusal is asked with another new contact, so it would really create one.
		$flow = $this->flow('import-contact-create', 'create', fn (): string => self::card(self::UIDS[count($this->contacts->cards[1]) - 1], 'Ana', ';Ana;;;'))
			->normalizing(fn (): array => $this->createdUris());
		(new FlowRunner($this, $this->gate, 'contacts'))->run($flow);

		$created = array_key_last($this->contacts->cards[1]);
		self::assertSame(['put personal/' . $created], $this->contacts->log);
		self::assertStringNotContainsString(self::UIDS[0], $created, 'the URI is random');
		self::assertSame([], $this->backups());
	}

	/**
	 * @param string $name name of the transcript
	 * @param string $operation grant of this kind of import
	 * @param \Closure(): string $vcard card to import now
	 * @return CriticalFlow the flow both kinds share
	 */
	private function flow(string $name, string $operation, \Closure $vcard): CriticalFlow {
		return (new CriticalFlow($name, 'contacts_import_contact', 'contacts', $operation,
			static fn (): array => ['addressbook' => self::BOOK, 'vcard' => $vcard()],
			fn (): array => $this->state()))
			->confirmingWith(static fn (mixed $plan, array $arguments): array => $arguments + ['confirm' => true, 'confirm_shared' => true]
				+ array_filter(['etag' => $plan->result->structuredContent->etag ?? null, 'plan_state' => $plan->result->structuredContent->plan_state ?? null]))
			// The address book turns out to belong to somebody else, which the plan did not say.
			->changing(function (): void {
				$this->contacts->books[0]['ownerPrincipal'] = 'principals/users/bob';
			})
			->withoutVisibility('Contacts are CardDAV objects, not Files nodes: no system tag or excluded folder can hide '
				. 'an address book or a card from MCP. Foreign and read-only books are permission refusals.');
	}

	/**
	 * @return array{cards: list<array{uri:string, etag:string, data:string}>, dav: list<string>, backups: list<array{path:string, vcard:string}>, files: list<string>}
	 *     the address books, the CardDAV requests, the backup copies in Files and the Files write log
	 */
	private function state(): array {
		return ['cards' => array_values($this->contacts->cards[1]), 'dav' => $this->contacts->log, 'backups' => $this->backups(), 'files' => $this->files->ops];
	}

	/** @return list<array{path:string, vcard:string}> every vCard file in the Files of alice, in creation order */
	private function backups(): array {
		$out = [];
		foreach ($this->files->nodes as $path => $node) {
			if ($node['type'] === 'file' && str_ends_with($path, '.vcf')) {
				$out[] = ['path' => $path, 'vcard' => $node['content']];
			}
		}
		return $out;
	}

	/** @return array<string, string> random name of each contact created by the import => placeholder, for the transcript */
	private function createdUris(): array {
		$map = [];
		foreach (array_diff(array_keys($this->contacts->cards[1]), ['c1.vcf']) as $uri) {
			self::assertMatchesRegularExpression('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}\.vcf$/', $uri);
			$map[basename($uri, '.vcf')] = '<random-uri#' . (count($map) + 1) . '>';
		}
		return $map;
	}

	/** @return array<string, string> random suffix of each backup file name => placeholder, for the transcript */
	private function backupSuffixes(): array {
		$map = [];
		foreach ($this->backups() as $backup) {
			if (preg_match(self::BACKUP_NAME, basename($backup['path']), $match) === 1) {
				$map[$match[1]] ??= '<random-backup-suffix#' . (count($map) + 1) . '>';
			}
		}
		return $map;
	}

	/**
	 * @param string $uid contact UID
	 * @param string $name formatted name
	 * @param string $structured N property
	 * @return string the vCard text as CardDAV stores it
	 */
	private static function card(string $uid, string $name, string $structured): string {
		return str_replace("\n", "\r\n", "BEGIN:VCARD\nVERSION:3.0\nUID:$uid\nFN:$name\nN:$structured\n"
			. "EMAIL;TYPE=WORK:$uid@example.invalid\nX-CUSTOM;X-PARAM=keep:intocado\nEND:VCARD\n");
	}
}
