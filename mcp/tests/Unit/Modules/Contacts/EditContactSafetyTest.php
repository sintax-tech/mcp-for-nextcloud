<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Contacts;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Tests\Unit\Tools\Contacts\ContactsScene;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What an edit refuses because of the format of the card, and what its plan says about entries the call did not name. */
final class EditContactSafetyTest extends TestCase {
	private ContactsScene $scene;

	/** @return void the books of the characterization */
	protected function setUp(): void {
		$this->scene = new ContactsScene($this);
	}

	/**
	 * @param string $card contact in an old format
	 * @param array<string, mixed> $fields typed fields
	 * @return void
	 */
	#[DataProvider('typedEdits')]
	public function testTypedFieldsOfAnOldFormatAreRefused(string $card, array $fields): void {
		$this->scene->contacts->plant(1, 'c1.vcf', $card);
		try {
			$this->edit($fields);
			self::fail('edited');
		} catch (ToolFailure $refusal) {
			self::assertStringContainsString('old vCard format', $refusal->getMessage());
			self::assertSame([], $this->scene->contacts->log);
			self::assertSame($card, $this->scene->contacts->cards[1]['c1.vcf']['data']);
		}
	}

	/** @return iterable<string, array{0:string, 1:array<string, mixed>}> every old format with every typed field */
	public static function typedEdits(): iterable {
		$fields = [
			'name parts' => ['structured_name' => ['given' => 'Bia']],
			'address' => ['addresses' => [['types' => ['home'], 'street' => 'Rua A', 'postcode' => '', 'city' => '', 'region' => '', 'country' => '']]],
			'typed phone' => ['phones' => [['value' => '1', 'types' => ['cell']]]],
			'e-mail label' => ['emails' => [['value' => 'a@example.invalid', 'types' => [], 'label' => 'Loja']]],
			'birthday' => ['birthday' => '2001-12-25'],
		];
		foreach (self::oldCards() as $format => $card) {
			foreach ($fields as $name => $arguments) {
				yield $format . ', ' . $name => [$card, $arguments];
			}
		}
	}

	/** @return void a plain field of an old card is written as before 1.8.0, commas included */
	public function testPlainFieldsOfAnOldFormatStillWork(): void {
		foreach (self::oldCards() as $format => $card) {
			$this->scene->contacts->plant(1, 'c1.vcf', $card);
			$this->edit(['title' => 'Diretora', 'phones' => ['9']]);
			$stored = $this->scene->contacts->cards[1]['c1.vcf']['data'];
			self::assertStringContainsString("TITLE:Diretora\r\n", $stored, $format);
			self::assertStringContainsString("TEL:9\r\n", $stored, $format);
			self::assertStringNotContainsString('Array', $stored, $format);
			self::assertSame(1, preg_match('/^N[^\r\n]*Dias[^\r\n]*Silva[^\r\n]*Ana/m', $stored), $format);
		}
	}

	/** @return void a label shared with an address is announced for the address too, in the plan and in its text */
	public function testThePlanNamesTheOtherEntriesOfASharedLabel(): void {
		$this->scene->contacts->plant(1, 'c1.vcf', ContactsScene::card('c1', 'Ana',
			"item1.TEL;TYPE=CELL:1\nitem1.ADR:;;Rua A;Curitiba;;;\nitem1.X-ABLabel:Antigo\nitem1.X-ABADR:br"));
		$plan = $this->plan(['phones' => [['value' => '1', 'types' => ['cell'], 'label' => 'Novo']]]);
		self::assertSame([['property' => 'ADR', 'value' => 'Rua A, Curitiba', 'before' => 'Antigo', 'after' => 'Novo']], $plan['shared_labels']);
		$body = (string)$this->scene->module()->renderPlan('contacts_edit_contact', $plan);
		self::assertMatchesRegularExpression('/Rua A, Curitiba.*Antigo → Novo/', $body);
		$cleared = $this->plan(['phones' => [['value' => '1', 'types' => ['cell'], 'label' => '']]]);
		self::assertSame('', $cleared['shared_labels'][0]['after']);
		self::assertArrayNotHasKey('shared_labels', $this->plan(['phones' => [['value' => '2', 'types' => ['cell']]]]));
		self::assertArrayNotHasKey('shared_labels', $this->plan(['phones' => []]), 'the address keeps the label');
	}

	/** @return array<string, string> cards whose family name has a comma, by format */
	private static function oldCards(): array {
		return [
			'2.1' => str_replace('VERSION:3.0', 'VERSION:2.1', ContactsScene::card('c1', 'Ana', "N:Dias,Silva;Ana;;;\nTEL:1")),
			'3.0 with quoted-printable' => ContactsScene::card('c1', 'Ana', "N;ENCODING=QUOTED-PRINTABLE:Dias,Silva;Ana;;;\nTEL:1"),
		];
	}

	/**
	 * @param array<string, mixed> $fields fields to edit
	 * @return array<string, mixed> plan of the edit
	 */
	private function plan(array $fields): array {
		return $this->scene->module()->preview('contacts_edit_contact', $fields + ['addressbook' => ContactsScene::PERSONAL, 'uri' => 'c1.vcf'], 'alice');
	}

	/**
	 * @param array<string, mixed> $fields fields to edit
	 * @return void
	 */
	private function edit(array $fields): void {
		$this->scene->module()->call('contacts_edit_contact', $fields + ['addressbook' => ContactsScene::PERSONAL, 'uri' => 'c1.vcf', 'confirm' => true], 'alice');
	}
}
