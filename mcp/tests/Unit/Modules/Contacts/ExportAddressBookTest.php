<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Contacts;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Contacts\Locating\ContactAccess;
use OCA\Mcp\Modules\Contacts\Locating\ContactStore;
use OCA\Mcp\Modules\Contacts\Reading\ExportAddressBookHandler;
use OCA\Mcp\Platform\FileAccess\InlineTransferLimit;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\Tools\Contacts\ContactsScene;
use PHPUnit\Framework\TestCase;

/** contacts_export_address_book: the whole visible address book in one file with its count, or a refusal that says why. */
final class ExportAddressBookTest extends TestCase {
	private ContactsScene $scene;

	/** @return void a shared book with two contacts */
	protected function setUp(): void {
		$this->scene = new ContactsScene($this);
		$this->scene->contacts->plant(2, 't2.vcf', rtrim(ContactsScene::card('t2', 'Ána', 'X-CUSTOM:fica')));
	}

	/** @return void every stored card is in the file as stored, and the count says how many */
	public function testExportsEveryContact(): void {
		[$text, $resource] = $this->export(ContactsScene::TEAM);
		$file = base64_decode($resource['resource']['blob'], true);
		self::assertSame(ContactsScene::card('t1', 'Tiago Souza', 'TEL:+55 11 91111-1111') . ContactsScene::card('t2', 'Ána', 'X-CUSTOM:fica'), $file);
		self::assertSame(['resource', 'text/vcard', 'nc://contacts/team.vcf'], [$resource['type'], $resource['resource']['mimeType'], $resource['resource']['uri']]);
		$metadata = json_decode($text['text'], true, 512, JSON_THROW_ON_ERROR);
		self::assertSame([2, strlen($file), hash('sha256', $file), 'Equipe'], [$metadata['contacts'], $metadata['size'], $metadata['sha256'], $metadata['name']]);
		self::assertSame([], $this->scene->contacts->log);
	}

	/** @return void a read-only book can be exported, and an empty one says it has no contact */
	public function testReadOnlyAndEmptyBooks(): void {
		self::assertStringContainsString('"contacts": 1', $this->export(ContactsScene::READ_ONLY)[0]['text']);
		$this->scene->contacts->cards[2] = [];
		self::assertStringContainsString('"contacts": 0', $this->export(ContactsScene::TEAM)[0]['text']);
	}

	/** @return void one byte over the limit is refused with the count and the limit; the exact limit passes */
	public function testTheLimitRefusesTheWholeExport(): void {
		$size = json_decode($this->export(ContactsScene::TEAM)[0]['text'], true, 512, JSON_THROW_ON_ERROR)['size'];
		$this->scene->limit = $size;
		self::assertCount(2, $this->export(ContactsScene::TEAM));
		$this->scene->limit = $size - 1;
		self::assertStringContainsString('2 contacts', $this->refusal(ContactsScene::TEAM));
	}

	/** @return void a stored contact without its end would swallow the next one, so nothing is exported */
	public function testADamagedContactIsNamed(): void {
		$this->scene->contacts->plant(2, 'quebrado.vcf', "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:X\r\n");
		self::assertStringContainsString('quebrado.vcf', $this->refusal(ContactsScene::TEAM));
	}

	/** @return void a stored object with two cards would make the count wrong */
	public function testAnObjectWithTwoCardsIsNamed(): void {
		$this->scene->contacts->plant(2, 'dois.vcf', ContactsScene::card('d1', 'Um', 'NOTE:x') . ContactsScene::card('d2', 'Dois', 'NOTE:x'));
		self::assertStringContainsString('dois.vcf', $this->refusal(ContactsScene::TEAM));
	}

	/** @return void a book far over the limit is refused at the first contact that passes it, without reading the others */
	public function testALargeBookIsNotLoaded(): void {
		for ($i = 0; $i < 60; $i++) {
			$this->scene->contacts->plant(2, "g$i.vcf", ContactsScene::card("g$i", 'Grande', 'NOTE:' . str_repeat('x', 100 * 1024)));
		}
		$reads = 0;
		$this->scene->contacts->onRead = static function () use (&$reads): void {
			$reads++;
		};
		self::assertStringContainsString('62 contacts', $this->refusal(ContactsScene::TEAM));
		self::assertSame(8, $reads, 'the two small contacts, five of 100 KiB under 512 KiB and the one that passes it');
	}

	/** @return void a contact removed while the book is read is not left out in silence */
	public function testAContactRemovedMeanwhileStopsTheExport(): void {
		$store = $this->createMock(ContactStore::class);
		$store->method('books')->willReturn($this->scene->contacts->books);
		$store->method('uris')->willReturn(['t1.vcf', 't2.vcf']);
		$store->method('card')->willReturnOnConsecutiveCalls($this->scene->contacts->cards[2]['t1.vcf'], null);
		$config = new InMemoryConfig();
		$this->expectExceptionMessage('changed while it was read');
		(new ExportAddressBookHandler(new ContactAccess($store), $store, new InlineTransferLimit($config->mock($this))))->handle('alice', ['addressbook' => ContactsScene::TEAM]);
	}

	/** @return void books the user cannot see, system books and the accounts catalog are refused */
	public function testOnlyVisibleBooksAreExported(): void {
		$users = '/remote.php/dav/addressbooks/users/';
		foreach ([$users . 'bob/personal/', $users . 'alice/system/', $users . 'alice/z-server-generated--system/'] as $path) {
			self::assertNotSame('', $this->refusal($path));
		}
	}

	/**
	 * @param string $path address book
	 * @return string message of the refusal
	 */
	private function refusal(string $path): string {
		try {
			$this->export($path);
		} catch (ToolFailure $refusal) {
			return $refusal->getMessage();
		}
		self::fail('exported ' . $path);
	}

	/**
	 * @param string $path address book
	 * @return list<array<string, mixed>> content of the answer
	 */
	private function export(string $path): array {
		return $this->scene->module()->call('contacts_export_address_book', ['addressbook' => $path], 'alice')['content'];
	}
}
