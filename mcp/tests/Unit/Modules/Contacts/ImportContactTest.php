<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Contacts;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Contacts\ContactsModule;
use OCA\Mcp\Modules\Contacts\Tools\ExportAddressBook;
use OCA\Mcp\Modules\Contacts\Tools\ImportContact;
use OCA\Mcp\Tests\Integration\Compat\LegacyCatalogContract;
use OCA\Mcp\Tests\Unit\Tools\Contacts\ContactsScene;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** contacts_import_contact: one whole card creates or replaces one contact, as planned, and says what the server stored. */
final class ImportContactTest extends TestCase {
	/** A UID no contact of the scene has. */
	private const UID = '3f2c8b1e-7a4d-4e9b-9c55-0d1f6a7b8c92';

	private ContactsScene $scene;
	private ContactsModule $module;

	/** @return void alice's books and the writable one bob shares with alice */
	protected function setUp(): void {
		$this->scene = new ContactsScene($this);
		$this->module = $this->scene->module();
	}

	/** @return void the tool uses the create and edit grants there are */
	public function testNeedsTheCreateOrTheEditGrant(): void {
		require_once __DIR__ . '/../../../Integration/Compat/LegacyCatalogContract.php';
		$definition = ImportContact::definition();
		self::assertSame(LegacyCatalogContract::CONTACTS_VCARD_TOOLS_1_8_0,
			[$definition->name => $definition->operation, ExportAddressBook::definition()->name => ExportAddressBook::definition()->operation]);
		self::assertSame(['create', 'edit'], $definition->grantAnyOf);
	}

	/** @return void a new UID creates a contact with exactly the text sent, unknown properties included */
	public function testANewUidCreatesTheContact(): void {
		$vcard = ContactsScene::card(self::UID, 'Ana Lima', "X-CUSTOM;X-P=1:fica\nitem1.TEL:+5511\nitem1.X-ABLabel:Praia");
		$plan = $this->plan($vcard);
		self::assertSame(['create', null, null], [$plan['import'], $plan['before'], $plan['etag']]);
		self::assertArrayNotHasKey('warnings', $plan);
		self::assertSame([], $this->scene->contacts->log);
		self::assertStringContainsString('Ana Lima', (string)$this->module->renderPlan('contacts_import_contact', $plan));

		$receipt = $this->confirm($vcard, $plan);
		self::assertSame(['create', 'imported'], [$receipt['import'], $receipt['outcome']]);
		self::assertMatchesRegularExpression('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}\.vcf$/', $receipt['uri']);
		self::assertStringNotContainsString(self::UID, $receipt['uri'], 'a URI nobody else can have chosen');
		self::assertSame($vcard, $this->scene->contacts->cards[1][$receipt['uri']]['data']);
		self::assertSame([], $this->scene->saves);
	}

	/** @return void an existing UID replaces the contact after a backup, and the plan names every property that goes */
	public function testAnExistingUidReplacesTheContact(): void {
		$old = $this->scene->contacts->cards[1]['c1.vcf'];
		$vcard = ContactsScene::card('c1', 'Maria Lima', 'TEL:+5511');
		$plan = $this->plan($vcard);
		self::assertSame(['update', 'Maria Souza', 'Maria Lima', $old['etag']], [$plan['import'], $plan['before']['name'], $plan['after']['name'], $plan['etag']]);
		self::assertSame(['added' => ['TEL'], 'changed' => ['FN'], 'removed' => ['EMAIL', 'X-CUSTOM']], $plan['changed_properties']);
		$body = (string)$this->module->renderPlan('contacts_import_contact', $plan);
		foreach (['Maria Souza', 'Maria Lima', 'EMAIL, X-CUSTOM', 'MCP backups/Contacts/Contatos'] as $said) {
			self::assertStringContainsString($said, $body);
		}
		$receipt = $this->confirm($vcard, $plan, ['id' => 'c1']);
		self::assertSame(['update', 'imported'], [$receipt['import'], $receipt['outcome']]);
		self::assertSame([$old['data']], array_column($this->scene->saves, 'vcard'));
		self::assertNotEmpty($receipt['backupPath']);
		self::assertSame($vcard, $this->scene->contacts->cards[1]['c1.vcf']['data']);
	}

	/** @return void an update without the ETag of its plan writes nothing */
	public function testAnUpdateNeedsTheEtag(): void {
		$vcard = ContactsScene::card('c1', 'Maria Lima', 'NOTE:x');
		$plan = $this->plan($vcard);
		$this->assertRefused(fn () => $this->confirm($vcard, ['etag' => null] + $plan), ArgumentValidationException::class);
		$this->assertRefused(fn () => $this->confirm($vcard, ['etag' => '"old"'] + $plan), ToolFailure::class);
	}

	/** @return void a confirmation cannot carry another card, or come without a plan */
	public function testOnlyThePlannedCardIsStored(): void {
		$vcard = ContactsScene::card(self::UID, 'Ana', 'NOTE:x');
		$plan = $this->plan($vcard);
		$this->assertRefused(fn () => $this->confirm(str_replace('NOTE:x', 'NOTE:y', $vcard), $plan), PlanChanged::class);
		$this->assertRefused(fn () => $this->confirm($vcard, ['plan_state' => null] + $plan), ArgumentValidationException::class);
	}

	/** @return void a card without UID receives a UUID v4, and the confirmed call stores the one of the plan */
	public function testACardWithoutUidReceivesOne(): void {
		$vcard = str_replace('UID:' . self::UID . "\r\n", '', ContactsScene::card(self::UID, 'Ana', 'NOTE:x'));
		$plan = $this->plan($vcard);
		self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $plan['after']['uid']);
		self::assertStringContainsString($plan['after']['uid'], $plan['warnings'][0]['message']);
		$receipt = $this->confirm($vcard, $plan);
		self::assertSame([$plan['after']['uid'], 'imported'], [$receipt['uid'], $receipt['outcome']]);
	}

	/** @return void a UID that is not a UUID is kept and said */
	public function testANonUuidUidIsAWarning(): void {
		$plan = $this->plan(ContactsScene::card('ana@empresa.example', 'Ana', 'NOTE:x'));
		self::assertNull($plan['uri']);
		self::assertStringContainsString('ana@empresa.example', $plan['warnings'][0]['message']);
	}

	/**
	 * @param array<string, mixed> $arguments arguments that change the call
	 * @param string $said part of the refusal
	 * @return void
	 */
	#[DataProvider('refused')]
	public function testRefusalsWriteNothing(array $arguments, string $said): void {
		$refusal = $this->assertRefused(fn () => $this->module->preview('contacts_import_contact', $arguments + self::arguments(), 'alice'), ToolFailure::class);
		self::assertStringContainsString($said, $refusal->getMessage());
		$this->assertRefused(fn () => $this->module->call('contacts_import_contact', $arguments + ['confirm' => true] + self::arguments(), 'alice'), ToolFailure::class);
	}

	/** @return array<string, array{0:array<string, mixed>, 1:string}> calls that must not write, and why */
	public static function refused(): array {
		$card = static fn (string $more, string $uid = self::UID): array => ['vcard' => ContactsScene::card($uid, 'Ana', $more)];
		$whole = ContactsScene::card(self::UID, 'Ana', 'NOTE:x');
		return [
			'two cards' => [['vcard' => $whole . $whole], '2 contacts'],
			'no end' => [['vcard' => str_replace('END:VCARD', '', $whole)], 'END:VCARD'],
			'text after the end' => [['vcard' => $whole . 'resto'], 'END:VCARD'],
			'broken line' => [$card("NOTE:x\nlinha solta"), 'line 6'],
			'line of a zero' => [$card("NOTE:x\n0"), 'line 6'],
			'unclosed quote' => [$card('TEL;TYPE="work:+55'), 'line 5'],
			'broken base64' => [$card('PHOTO;ENCODING=b;TYPE=JPEG:/9j/4*AQ'), 'encoding of line 5'],
			'another character set' => [$card('NOTE;CHARSET=ISO-8859-1:x'), 'encoding of line 5'],
			'invalid UTF-8' => [$card("NOTE:ol\xE1"), 'characters'],
			'lost character' => [$card("NOTE:ol\u{FFFD}"), 'characters'],
			'quoted-printable' => [$card('NOTE;ENCODING=QUOTED-PRINTABLE:ol=C3=A1'), '3.0 and 4.0'],
			'vCard 2.1' => [['vcard' => str_replace('3.0', '2.1', $whole)], '3.0 and 4.0'],
			'U+FFFE' => [$card("NOTE:a\u{FFFE}"), 'characters'],
			'U+FFFF' => [$card("NOTE:a\u{FFFF}"), 'characters'],
			'control character' => [$card("NOTE:a\x0Bb"), 'characters'],
			'lone surrogate' => [$card("NOTE:a\xED\xA0\x80"), 'characters'],
			'remote photo' => [$card('PHOTO;VALUE=uri:https://example.invalid/a.jpg'), 'line 5 has a photo, logo, sound or key'],
			'remote photo of another client' => [$card('item1.PHOTO;ENCODING=x;TYPE=JPEG:https\://example.invalid/a.jpg'), 'line 5 has a photo, logo, sound or key'],
			'remote logo' => [$card('LOGO:http://example.invalid/a.png'), 'line 5 has a photo, logo, sound or key'],
			'local sound' => [$card('SOUND:file:///etc/passwd'), 'line 5 has a photo, logo, sound or key'],
			'remote key' => [$card('KEY:https://example.invalid/key.asc'), 'line 5 has a photo, logo, sound or key'],
			'remote key with a tab' => [$card("KEY:ht\ttps://example.invalid/key.asc"), 'line 5 has a photo, logo, sound or key'],
			'key as text' => [$card('KEY;TYPE=PGP:texto da chave'), 'line 5 has a photo, logo, sound or key'],
			'photo without content' => [$card('PHOTO:'), 'line 5 has a photo, logo, sound or key'],
			'two names' => [$card('FN:Bia'), 'display name'],
			'two UIDs' => [$card('UID:outro-uid-qualquer'), 'more than one UID'],
			'empty UID' => [$card('NOTE:x', ''), 'is empty'],
			'digits UID' => [$card('NOTE:x', '48151623'), 'is empty'],
			'sequential UID' => [$card('NOTE:x', 'abcdefgh'), 'is empty'],
			'falling UID' => [$card('NOTE:x', 'hgfedcba'), 'is empty'],
			'zeros UID' => [$card('NOTE:x', '00000000-0000-4000-8000-000000000001'), 'is empty'],
			'id of another contact' => [['id' => 'c2'], '“c2” and the UID of the card “' . self::UID . '”'],
			'id without a UID' => [['id' => 'c1', 'vcard' => str_replace('UID:' . self::UID . "\r\n", '', $whole)], '“c1”'],
			'read-only book' => [['addressbook' => ContactsScene::READ_ONLY], ''],
			'hidden book' => [['addressbook' => '/remote.php/dav/addressbooks/users/bob/personal/'], ''],
			'accounts catalog' => [['addressbook' => '/remote.php/dav/addressbooks/users/alice/z-server-generated--system/'], 'read-only'],
			'etag for a new contact' => [['etag' => '"x"'], ''],
		];
	}

	/** @return void an existing contact in an old format is not replaced */
	public function testAnOldStoredContactIsNotReplaced(): void {
		$this->scene->contacts->plant(1, 'c1.vcf', str_replace('3.0', '2.1', ContactsScene::card('c1', 'Maria', 'NOTE:x')));
		$this->assertRefused(fn () => $this->plan(ContactsScene::card('c1', 'Maria', 'NOTE:y')), ToolFailure::class);
	}

	/** @return void two contacts with one UID need the URI of one of them */
	public function testADuplicatedUidNeedsTheUri(): void {
		$this->scene->contacts->plant(1, 'copia.vcf', ContactsScene::card('c1', 'Maria', 'NOTE:x'));
		$vcard = ContactsScene::card('c1', 'Maria', 'NOTE:y');
		$this->assertRefused(fn () => $this->plan($vcard), ToolFailure::class);
		self::assertSame('copia.vcf', $this->plan($vcard, ['id' => 'copia.vcf'])['uri']);
	}

	/** @return void a UID another readable address book has is refused with the name of that book and nothing of the contact */
	public function testAUidOfAnotherAddressBookIsRefused(): void {
		$foreign = ContactsScene::card(self::UID, 'Nome secreto', 'NOTE:privado');
		foreach ([4 => 'Somente leitura', 2 => 'Equipe'] as $book => $name) {
			$this->scene->contacts->plant($book, 'x.vcf', $foreign);
			$vcard = ContactsScene::card(self::UID, 'Ana', 'NOTE:x');
			foreach ([fn () => $this->plan($vcard), fn () => $this->confirm($vcard, ['etag' => null, 'plan_state' => str_repeat('0', 64)])] as $call) {
				$message = $this->assertRefused($call, ToolFailure::class)->getMessage();
				self::assertStringContainsString('“' . $name . '”', $message);
				self::assertStringContainsString(self::UID, $message);
				self::assertDoesNotMatchRegularExpression('/secreto|privado|x\.vcf/', $message);
			}
			unset($this->scene->contacts->cards[$book]['x.vcf']);
		}
	}

	/** @return void a contact that appears in another address book after the plan stops the confirmed call */
	public function testAUidThatAppearsElsewhereAfterThePlanIsRefused(): void {
		$vcard = ContactsScene::card(self::UID, 'Ana', 'NOTE:x');
		$plan = $this->plan($vcard);
		$this->scene->contacts->plant(2, 'x.vcf', $vcard);
		$this->assertRefused(fn () => $this->confirm($vcard, $plan), ToolFailure::class);
	}

	/** @return void the name of the other address book is shown without hidden characters */
	public function testTheNameOfTheOtherAddressBookIsVisibleText(): void {
		$this->scene->contacts->books[1]['displayName'] = "Equi\u{202E}pe";
		$this->scene->contacts->plant(2, 'x.vcf', ContactsScene::card(self::UID, 'Bia', 'NOTE:x'));
		$message = $this->assertRefused(fn () => $this->plan(ContactsScene::card(self::UID, 'Ana', 'NOTE:x')), ToolFailure::class)->getMessage();
		self::assertStringContainsString("“Equi\u{FFFD}pe”", $message);
	}

	/** @return void the accounts catalog is never searched: its UIDs are account IDs */
	public function testTheAccountsCatalogIsNotSearched(): void {
		$this->scene->contacts->plant(5, 'x.vcf', ContactsScene::card(self::UID, 'Conta', 'NOTE:x'));
		self::assertSame('create', $this->plan(ContactsScene::card(self::UID, 'Ana', 'NOTE:x'))['import']);
		self::assertSame([2, 3, 4, 6], $this->scene->contacts->searched);
	}

	/** @return void the contact of the chosen book is still replaced when another book has the same UID */
	public function testAnUpdateDoesNotSearchTheOtherBooks(): void {
		$this->scene->contacts->plant(2, 'x.vcf', ContactsScene::card('c1', 'Maria', 'NOTE:x'));
		self::assertSame('update', $this->plan(ContactsScene::card('c1', 'Maria Lima', 'NOTE:x'))['import']);
		self::assertSame([], $this->scene->contacts->searched);
	}

	/** @return void two long UIDs that only differ after what the native index keeps are not the same contact */
	public function testALongUidIsComparedWhole(): void {
		$start = str_repeat('uid-longo.', 26);
		$this->scene->contacts->plant(2, 'x.vcf', ContactsScene::card($start . 'a', 'Bia', 'NOTE:x'));
		self::assertSame('create', $this->plan(ContactsScene::card($start . 'b', 'Ana', 'NOTE:x'))['import']);
		$this->assertRefused(fn () => $this->plan(ContactsScene::card($start . 'a', 'Ana', 'NOTE:x')), ToolFailure::class);
	}

	/** @return void an id that is the URI of a contact names that contact, even when the UID sent is the same text */
	public function testAnIdNamesTheUriFirst(): void {
		$this->scene->contacts->plant(1, 'ana.vcf', ContactsScene::card('uid-da-ana', 'Ana', 'NOTE:x'));
		$this->scene->contacts->plant(1, 'b.vcf', ContactsScene::card('ana.vcf', 'Bia', 'NOTE:x'));
		$vcard = ContactsScene::card('ana.vcf', 'Bia Lima', 'NOTE:y');
		$this->assertRefused(fn () => $this->plan($vcard, ['id' => 'ana.vcf']), ToolFailure::class);
		self::assertSame('b.vcf', $this->plan($vcard, ['id' => 'b.vcf'])['uri']);
		self::assertSame('b.vcf', $this->plan($vcard)['uri']);
	}

	/** @return void files inside the card are accepted */
	public function testEmbeddedFilesAreAccepted(): void {
		foreach (['PHOTO;ENCODING=b;TYPE=JPEG:/9j/4AAQ', 'PHOTO;VALUE=uri:data:image/jpeg;base64,/9j/4AAQ', 'KEY:data:application/pgp-keys;base64,/9j/4AAQ'] as $line) {
			self::assertSame('create', $this->plan(ContactsScene::card(self::UID, 'Ana', $line))['import'], $line);
		}
	}

	/** @return void a creation the server carried out as an update is never called imported, even with the text sent */
	public function testACreationAnsweredAsAnUpdateIsUncertain(): void {
		$vcard = ContactsScene::card(self::UID, 'Ana', 'NOTE:x');
		$plan = $this->plan($vcard);
		$this->scene->contacts->afterStore = static fn () => throw new \RuntimeException('Unexpected CardDAV status');
		self::assertSame('uncertain', $this->confirm($vcard, $plan)['outcome']);
	}

	/** @return void each kind of write needs its own grant, whatever the other one allows */
	public function testEachKindNeedsItsGrant(): void {
		foreach (['create' => 'c1', 'edit' => self::UID] as $granted => $uid) {
			$grants = $this->createMock(GrantPolicy::class);
			$grants->method('granted')->willReturnCallback(static fn (string $user, string $module, string $operation): bool => $operation === $granted);
			$this->scene->grants = $grants;
			$this->module = $this->scene->module();
			$refusal = $this->assertRefused(fn () => $this->plan(ContactsScene::card($uid, 'Ana', 'NOTE:x')), ToolFailure::class);
			self::assertSame(ToolFailure::FORBIDDEN, $refusal->getMessage());
		}
	}

	/** @return void a shared address book needs its own confirmation */
	public function testASharedBookIsAcknowledged(): void {
		$vcard = ContactsScene::card(self::UID, 'Ana', 'NOTE:x');
		$plan = $this->plan($vcard, ['addressbook' => ContactsScene::TEAM]);
		self::assertSame(['bob'], array_column($plan['shared'], 'owner'));
		$team = ['addressbook' => ContactsScene::TEAM];
		$this->assertRefused(fn () => $this->confirm($vcard, $plan, $team), ToolFailure::class);
		self::assertSame('imported', $this->confirm($vcard, $plan, $team + ['confirm_shared' => true])['outcome']);
	}

	/** @return void a failed backup, or an edit while it is written, stops the update */
	public function testTheBackupComesFirst(): void {
		$vcard = ContactsScene::card('c1', 'Maria Lima', 'NOTE:x');
		$plan = $this->plan($vcard);
		$this->scene->backupFails = true;
		$this->assertRefused(fn () => $this->confirm($vcard, $plan), \RuntimeException::class);
		$this->scene->backupFails = false;
		$this->scene->duringBackup = fn () => $this->scene->contacts->plant(1, 'c1.vcf', ContactsScene::card('c1', 'Outra', 'NOTE:y'));
		try {
			$this->confirm($vcard, $plan);
			self::fail('replaced a newer edit');
		} catch (\OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure $refusal) {
			self::assertSame(ToolFailure::CONFLICT, $refusal->getMessage(), 'the refusal is the same, marked because the copy stays');
			self::assertSame([], $this->scene->contacts->log);
		}
	}

	/** @return void a card the server changed is reported, not hidden */
	public function testAStoredDifferenceIsReported(): void {
		$vcard = ContactsScene::card(self::UID, 'Ana', 'NOTE:x');
		$plan = $this->plan($vcard);
		$this->scene->contacts->onStore = static fn (string $data): string => str_replace("NOTE:x\r\n", '', $data);
		self::assertSame('stored_differs', $this->confirm($vcard, $plan)['outcome']);
	}

	/** @return void a refusal of the server is an error, and a failure that cannot be checked is uncertain */
	public function testAServerFailureNeverClaimsSuccess(): void {
		$vcard = ContactsScene::card('c1', 'Maria Lima', 'NOTE:x');
		$plan = $this->plan($vcard);
		$this->scene->contacts->onUpdate = static fn () => throw new \RuntimeException('Unexpected CardDAV status');
		$before = $this->scene->contacts->cards;
		try {
			$this->confirm($vcard, $plan);
			self::fail('imported');
		} catch (\RuntimeException $failure) {
			self::assertSame('Unexpected CardDAV status', $failure->getMessage());
			self::assertSame($before, $this->scene->contacts->cards);
		}
		$this->scene->contacts->onRead = fn () => count($this->scene->contacts->log) >= 2 ? throw new \RuntimeException('database gone') : null;
		$receipt = $this->confirm($vcard, $plan);
		self::assertSame('uncertain', $receipt['outcome']);
		self::assertNotEmpty($receipt['backupPath']);
	}

	/**
	 * @param \Closure $call call that must fail
	 * @param class-string<\Throwable> $type expected failure
	 * @return \Throwable the failure, after checking that nothing was written
	 */
	private function assertRefused(\Closure $call, string $type): \Throwable {
		$before = $this->scene->contacts->state();
		try {
			$call();
		} catch (\Throwable $refusal) {
			self::assertInstanceOf($type, $refusal, $refusal->getMessage());
			self::assertSame($before, $this->scene->contacts->state());
			return $refusal;
		}
		self::fail('accepted');
	}

	/**
	 * @param string $vcard card to import
	 * @param array<string, mixed> $changes other arguments
	 * @return array<string, mixed> its plan
	 */
	private function plan(string $vcard, array $changes = []): array {
		return $this->module->preview('contacts_import_contact', $changes + ['vcard' => $vcard] + self::arguments(), 'alice');
	}

	/**
	 * @param string $vcard card to import
	 * @param array<string, mixed> $plan plan being confirmed
	 * @param array<string, mixed> $changes other arguments
	 * @return array<string, mixed> receipt of the confirmed import
	 */
	private function confirm(string $vcard, array $plan, array $changes = []): array {
		$approved = array_filter(['etag' => $plan['etag'], 'plan_state' => $plan['plan_state']]) + ['confirm' => true];
		$result = $this->module->call('contacts_import_contact', $changes + $approved + ['vcard' => $vcard] + self::arguments(), 'alice');
		return json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
	}

	/** @return array<string, mixed> a new contact for the personal book of alice */
	private static function arguments(): array {
		return ['addressbook' => ContactsScene::PERSONAL, 'vcard' => ContactsScene::card(self::UID, 'Ana', 'NOTE:x')];
	}
}
