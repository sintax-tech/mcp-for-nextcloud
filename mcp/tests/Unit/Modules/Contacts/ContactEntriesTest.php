<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Contacts;

use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidator;
use OCA\Mcp\Modules\Contacts\Cards\ContactCard;
use OCA\Mcp\Modules\Contacts\Tools\CreateContact;
use OCA\Mcp\Modules\Contacts\Tools\EditContact;
use OCA\Mcp\Tests\Integration\Compat\LegacyCatalogContract;
use OCA\Mcp\Tests\Unit\Tools\Contacts\ContactsScene;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Addresses, typed e-mails and phones and the parts of the name: write, clear, omit and preserve what was not touched. */
final class ContactEntriesTest extends TestCase {
	/** Contact with a grouped, labelled and parameterized entry of every kind. */
	private const LINES = "N:Souza;Maria;Clara;Dra.;\nEMAIL;TYPE=HOME;X-KEEP=1:casa@example.invalid\n"
		. "item1.TEL;TYPE=CELL,PREF:123\nitem1.X-ABLabel:_\$!<Mobile>!\$_\n"
		. "item2.ADR;TYPE=WORK;X-KEEP=2:;Sala 4;Rua A\\, 10;Curitiba;PR;80000-000;Brasil\nitem2.X-ABLabel:Matriz\nitem2.X-ABADR:br\n"
		. 'X-CUSTOM:intocado';

	/** One complete address argument. */
	private const ADDRESS = ['types' => ['home'], 'street' => 'Rua B, 20', 'postcode' => '01000-000', 'city' => 'São Paulo',
		'region' => 'SP', 'country' => 'Brasil', 'pobox' => ''];

	/** @return void both writes add only the reviewed optional arguments to those they already had */
	public function testTheWritesOnlyAddTheReviewedOptionalFields(): void {
		require_once __DIR__ . '/../../../Integration/Compat/LegacyCatalogContract.php';
		$known = ['addressbook', 'plan_state', 'uri', 'name', 'emails', 'phones', 'organization', 'title', 'note', 'url', 'etag', 'confirm_shared'];
		foreach ([CreateContact::definition()->inputSchema, EditContact::definition()->inputSchema] as $schema) {
			self::assertSame([], array_diff(LegacyCatalogContract::CONTACTS_FIELDS_1_8_0, array_keys((array)$schema['properties'])));
			self::assertSame([], array_diff(array_keys((array)$schema['properties']), $known, LegacyCatalogContract::CONTACTS_FIELDS_1_8_0));
			self::assertSame([], array_intersect(LegacyCatalogContract::CONTACTS_FIELDS_1_8_0, $schema['required']));
		}
	}

	/** @return void a create stores every part where vCard expects it and reads it back */
	public function testCreateWritesEveryEntry(): void {
		$card = (new ContactCard())->create([
			'name' => 'Maria', 'structured_name' => ['family' => 'Souza', 'given' => 'Maria'],
			'emails' => ['simples@example.invalid', ['value' => 'w@example.invalid', 'types' => ['work'], 'preferred' => true]],
			'phones' => [['value' => '456', 'types' => ['cell', 'work'], 'label' => 'Plantão']],
			'addresses' => [['label' => 'Praia', 'preferred' => true, 'pobox' => '77'] + self::ADDRESS],
		], 'u1');
		$text = self::unfolded($card->serialize());
		foreach (['N:Souza;Maria;;;', 'EMAIL:simples@example.invalid', 'EMAIL;TYPE=WORK,PREF:w@example.invalid', 'item1.TEL;TYPE=CELL,WORK:456',
			'item1.X-ABLabel:Plantão', 'item2.ADR;TYPE=HOME,PREF:77;;Rua B\, 20;São Paulo;SP;01000-000;Brasil', 'item2.X-ABLabel:Praia'] as $line) {
			self::assertStringContainsStringIgnoringCase($line . "\r\n", $text);
		}
		$item = (new ContactCard())->item($card);
		self::assertSame(['simples@example.invalid', 'w@example.invalid'], $item['emails']);
		self::assertSame(['value' => 'w@example.invalid', 'types' => ['work'], 'preferred' => true, 'label' => ''], $item['email_details'][1]);
		self::assertSame(['types' => ['home'], 'preferred' => true, 'label' => 'Praia', 'street' => 'Rua B, 20', 'extended' => '',
			'postcode' => '01000-000', 'city' => 'São Paulo', 'region' => 'SP', 'country' => 'Brasil', 'pobox' => '77'], $item['addresses'][0]);
	}

	/** @return void what an edit does not name keeps its value, parameters, group and label */
	public function testOmittedFieldsStayByteForByte(): void {
		$before = self::card();
		$after = (new ContactCard())->patch($before, ['title' => 'Diretora']);
		self::assertSame($before->serialize(), str_replace("TITLE:Diretora\r\n", '', $after->serialize()));
	}

	/** @return void the objects Read contact returns can be sent back without changing the card */
	public function testSendingBackWhatWasReadChangesNothing(): void {
		$before = self::card();
		$item = (new ContactCard())->item($before);
		$arguments = ['emails' => $item['email_details'], 'phones' => $item['phone_details'], 'addresses' => $item['addresses'], 'structured_name' => $item['structured_name']];
		$schema = EditContact::definition()->inputSchema;
		$validated = ArgumentValidator::validate($schema, ['addressbook' => 'a', 'uri' => 'b'] + $arguments);
		self::assertSame($before->serialize(), (new ContactCard())->patch($before, $validated)->serialize());
		self::assertSame('Mobile', $item['phone_details'][0]['label']);
		self::assertTrue($item['phone_details'][0]['preferred']);
	}

	/** @return void a plain string changes the value alone, as before 1.8.0 */
	public function testAPlainStringKeepsTypesGroupAndLabel(): void {
		$text = self::patched(['emails' => ['nova@example.invalid'], 'phones' => ['999']]);
		self::assertStringContainsString("EMAIL;TYPE=HOME;X-KEEP=1:nova@example.invalid\r\n", $text);
		self::assertStringContainsStringIgnoringCase("item1.TEL;TYPE=CELL,PREF:999\r\nitem1.X-ABLabel:_\$!<Mobile>!\$_\r\n", $text);
	}

	/** @return void an object changes the types and keeps the foreign parameter, the group and the omitted mark and label */
	public function testAnObjectReplacesTheTypesOnly(): void {
		$text = self::patched(['emails' => [['value' => 'casa@example.invalid', 'types' => ['work', 'x-novo']]],
			'phones' => [['value' => '123', 'types' => ['work']]]]);
		self::assertMatchesRegularExpression('/EMAIL;X-KEEP=1;TYPE=WORK,X-NOVO:casa@example.invalid\r\n/', $text);
		self::assertStringContainsStringIgnoringCase("item1.TEL;TYPE=WORK,PREF:123\r\nitem1.X-ABLabel:_\$!<Mobile>!\$_\r\n", $text);
		self::assertStringNotContainsStringIgnoringCase("item1.X-ABLabel", self::patched(['phones' => [['value' => '123', 'types' => [], 'preferred' => false, 'label' => '']]]));
	}

	/** @return void an address edit keeps its parameters, group and the suite the call did not name */
	public function testAddressEditKeepsTheRest(): void {
		$text = self::patched(['addresses' => [['types' => ['work']] + self::ADDRESS]]);
		self::assertStringContainsStringIgnoringCase("item2.ADR;TYPE=WORK;X-KEEP=2:;Sala 4;Rua B\\, 20;São Paulo;SP;01000-000;Brasil\r\n", $text);
		self::assertStringContainsStringIgnoringCase("item2.X-ABLabel:Matriz\r\n", $text);
		self::assertStringContainsString(';;Rua B', self::patched(['addresses' => [['extended' => ''] + self::ADDRESS]]));
		$cleared = self::patched(['addresses' => []]);
		self::assertStringNotContainsStringIgnoringCase('.ADR', $cleared);
		self::assertStringContainsString("X-CUSTOM:intocado\r\n", $cleared);
	}

	/** @return void a label changes inside its group, so the extensions of the group stay with their address */
	public function testALabelChangesInsideItsGroup(): void {
		$cards = new ContactCard();
		$card = $cards->parse(ContactsScene::card('u1', 'Maria', "item1.ADR:;;Rua A;;;;\nitem1.TEL:1\nitem1.X-ABLabel:Antigo\nitem1.X-ABADR:br"));
		$address = $cards->item($card)['addresses'][0];
		$text = $cards->patch($card, ['addresses' => [['label' => 'Novo'] + $address]])->serialize();
		foreach (['item1.ADR:;;Rua A;;;;', 'item1.TEL:1', 'item1.X-ABLabel:Novo', 'item1.X-ABADR:br'] as $line) {
			self::assertStringContainsStringIgnoringCase($line . "\r\n", $text);
		}
		self::assertStringNotContainsStringIgnoringCase('Antigo', $text);
		$without = $cards->patch($card, ['addresses' => []])->serialize();
		self::assertStringContainsStringIgnoringCase('item1.X-ABLabel:Antigo', $without, 'the phone still uses the group');
	}

	/** @return void removing an entry never removes an extension, and its label goes only when the group has nothing else */
	public function testRemovingAnEntryKeepsUnknownExtensions(): void {
		$text = self::patched(['addresses' => []]);
		self::assertStringContainsStringIgnoringCase("item2.X-ABLabel:Matriz\r\nitem2.X-ABADR:br\r\n", $text);
		self::assertStringNotContainsStringIgnoringCase('item1.', self::patched(['phones' => []]));
		$cards = new ContactCard();
		$card = $cards->parse(ContactsScene::card('u1', 'Ana', "item1.TEL:1\nitem1.X-ABLabel:Loja\nitem1.X-CUSTOM;X-KEEP=1:dado"));
		$without = $cards->patch($card, ['phones' => []])->serialize();
		self::assertStringContainsStringIgnoringCase("item1.X-CUSTOM;X-KEEP=1:dado\r\n", $without);
		self::assertStringNotContainsString('TEL', $without);
	}

	/**
	 * Components with several values stay lists, and an escaped comma stays escaped. The lines are written out here,
	 * because two serializations by the same parser would agree on the same mistake.
	 *
	 * @param array<string, mixed> $arguments edit that does not touch the lists
	 * @param string $name expected N line
	 * @return void
	 */
	#[DataProvider('edits')]
	public function testComponentsWithSeveralValuesSurviveAnEdit(array $arguments, string $name): void {
		$cards = new ContactCard();
		$card = $cards->parse(ContactsScene::card('u1', 'Ana', "N:Dias,Silva;Ana;Rosa\\, Maria,Lia;;\nADR;TYPE=HOME;X-A=\"a:b\":;;Rua A,Rua B\\;C;Cidade;;;"));
		$text = self::unfolded($cards->patch($card, $arguments)->serialize());
		self::assertStringContainsString($name . "\r\n", $text);
		self::assertStringContainsString(":;;Rua A,Rua B\\;C;Cidade;", $text);
	}

	/** @return array<string, array{0:array<string, mixed>, 1:string}> edit and the N it leaves */
	public static function edits(): array {
		$same = 'N:Dias,Silva;Ana;Rosa\\, Maria,Lia;;';
		return [
			'another field' => [['title' => 'X'], $same],
			'one part of the name' => [['structured_name' => ['given' => 'Bia']], 'N:Dias,Silva;Bia;Rosa\\, Maria,Lia;;'],
			'the list sent back as it was read' => [['structured_name' => ['family' => 'Dias,Silva', 'given' => 'Ana']], $same],
			'a list replaced by a text' => [['structured_name' => ['family' => 'Lima']], 'N:Lima;Ana;Rosa\\, Maria,Lia;;'],
			'the city of the address' => [['addresses' => [['types' => ['home'], 'street' => 'Rua A,Rua B;C', 'city' => 'Cidade']]], $same],
		];
	}

	/** @return void hidden characters of a component with several values are marked like any other text */
	public function testAComponentWithSeveralValuesIsMarkedForDisplay(): void {
		$cards = new ContactCard();
		$item = $cards->displayItem($cards->parse(ContactsScene::card('u1', 'Ana', "N:Di\u{202E}as,Silva;Ana;;;")));
		self::assertStringNotContainsString("\u{202E}", json_encode($item, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
		self::assertSame("Di\u{FFFD}as,Silva", $item['structured_name']['family']);
	}

	/** @return void the parts not sent stay, an empty object clears, and the display name never moves */
	public function testStructuredNameIsIndependentOfTheDisplayName(): void {
		$text = self::patched(['structured_name' => ['family' => 'Lima']]);
		self::assertStringContainsString("N:Lima;Maria;Clara;Dra.;\r\n", $text);
		self::assertStringContainsString("FN:Maria Souza\r\n", $text);
		self::assertStringContainsString("\nN:;;;;\r\n", self::patched(['structured_name' => []]), 'N is mandatory in vCard 3.0');
		$cards = new ContactCard();
		$modern = $cards->parse("BEGIN:VCARD\r\nVERSION:4.0\r\nUID:u\r\nFN:M\r\nN:A;B;;;\r\nEND:VCARD\r\n");
		self::assertStringNotContainsString("\nN:", $cards->patch($modern, ['structured_name' => []])->serialize());
		self::assertStringContainsString("N:Souza;Maria;Clara;Dra.;\r\n", self::patched(['name' => 'Outro nome']));
	}

	/** @return void vCard 4.0 marks the preferred entry with its own parameter, and reads both forms */
	public function testVcardFourUsesThePrefParameter(): void {
		$cards = new ContactCard();
		$card = $cards->parse("BEGIN:VCARD\r\nVERSION:4.0\r\nUID:u\r\nFN:M\r\nEMAIL;TYPE=home:a@example.invalid\r\nEND:VCARD\r\n");
		$after = $cards->patch($card, ['emails' => [['value' => 'a@example.invalid', 'types' => ['home'], 'preferred' => true]]]);
		self::assertStringContainsString('EMAIL;PREF=1;TYPE=home:a@example.invalid', $after->serialize());
		self::assertTrue($cards->item($after)['email_details'][0]['preferred']);
		$off = $cards->patch($after, ['emails' => [['value' => 'a@example.invalid', 'types' => ['home'], 'preferred' => false]]]);
		self::assertStringContainsString('EMAIL;TYPE=home:a@example.invalid', $off->serialize());
		$second = $cards->parse(str_replace('PREF=1', 'PREF=2', $after->serialize()));
		$email = ['value' => 'a@example.invalid', 'types' => ['home']];
		self::assertStringContainsString('PREF=1', $cards->patch($second, ['emails' => [$email + ['preferred' => true]]])->serialize());
		self::assertStringContainsString('PREF=2', $cards->patch($second, ['emails' => [['types' => ['work']] + $email]])->serialize());
	}

	/**
	 * @param array<string, mixed> $arguments refused fields
	 * @param string $field argument the refusal names
	 * @return void
	 */
	#[DataProvider('refusals')]
	public function testRefusals(array $arguments, string $field): void {
		try {
			(new ContactCard())->patch(self::card(), $arguments);
			self::fail('accepted');
		} catch (ArgumentValidationException $refusal) {
			self::assertSame($field, $refusal->details()['field']);
		}
	}

	/** @return array<string, array{0:array<string, mixed>, 1:string}> arguments the card cannot hold */
	public static function refusals(): array {
		return [
			'preferred alone' => [['emails' => [['value' => 'a', 'types' => [], 'preferred' => true]]], 'emails[0].preferred'],
			'pref as a type' => [['phones' => ['1', ['value' => 'a', 'types' => ['PREF']]]], 'phones[1].types'],
			'malformed type' => [['emails' => [['value' => 'a', 'types' => ['a;b']]]], 'emails[0].types'],
			'empty address' => [['addresses' => [['types' => ['home'], 'extended' => ''] + array_fill_keys(array_keys(self::ADDRESS), '')]], 'addresses[0]'],
		];
	}

	/** @return \Sabre\VObject\Component\VCard the contact of {@see LINES} */
	private static function card(): \Sabre\VObject\Component\VCard {
		return (new ContactCard())->parse(ContactsScene::card('u1', 'Maria Souza', self::LINES));
	}

	/**
	 * @param array<string, mixed> $arguments fields to edit
	 * @return string the edited card, unfolded
	 */
	private static function patched(array $arguments): string {
		return self::unfolded((new ContactCard())->patch(self::card(), $arguments)->serialize());
	}

	/**
	 * @param string $vcard serialized card
	 * @return string the same text with every property on one line
	 */
	private static function unfolded(string $vcard): string {
		return str_replace("\r\n ", '', $vcard);
	}
}
