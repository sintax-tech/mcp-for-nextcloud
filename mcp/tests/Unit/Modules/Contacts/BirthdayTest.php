<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Contacts;

use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Contacts\Cards\ContactCard;
use OCA\Mcp\Tests\Unit\Tools\Contacts\ContactsScene;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The birthday with and without a year, its round trip and the dates of other clients. */
final class BirthdayTest extends TestCase {
	/** Stored form of a birthday without a year. */
	private const YEARLESS = 'BDAY;VALUE=DATE;X-APPLE-OMIT-YEAR=1604:1604-02-29';

	/**
	 * @param string $argument birthday sent
	 * @param string $line stored property
	 * @param string $read birthday read back
	 * @return void
	 */
	#[DataProvider('dates')]
	public function testRoundTrip(string $argument, string $line, string $read): void {
		$cards = new ContactCard();
		$card = $cards->create(['name' => 'Maria', 'birthday' => $argument], 'u1');
		self::assertStringContainsString($line . "\r\n", $card->serialize());
		$item = $cards->item($cards->parse($card->serialize()));
		self::assertSame($read, $item['birthday']);
		self::assertSame($card->serialize(), $cards->patch($card, ['birthday' => $read])->serialize());
		foreach ($item['properties'] as $property) {
			self::assertStringNotContainsString('1604', (string)$property['value']);
		}
	}

	/** @return array<string, array{0:string, 1:string, 2:string}> argument, stored line and reading */
	public static function dates(): array {
		return [
			'with a year' => ['1980-05-17', 'BDAY;VALUE=DATE:1980-05-17', '1980-05-17'],
			'without a year' => ['--02-29', self::YEARLESS, '--02-29'],
			'without a year, short' => ['02-29', self::YEARLESS, '--02-29'],
			'the placeholder year' => ['1604-02-29', self::YEARLESS, '--02-29'],
		];
	}

	/**
	 * @param string $line property another client stored
	 * @param string $read birthday shown
	 * @return void
	 */
	#[DataProvider('foreign')]
	public function testReadsOtherClientsAndLeavesThemAlone(string $line, string $read): void {
		$cards = new ContactCard();
		$card = $cards->parse(ContactsScene::card('u1', 'Maria', $line));
		self::assertSame($read, $cards->item($card)['birthday']);
		foreach ([['title' => 'X'], ['title' => 'X', 'birthday' => $read]] as $arguments) {
			if (preg_match('/^(\d{4}|-)-\d\d-\d\d$/', $read) === 1 || !isset($arguments['birthday'])) {
				self::assertStringContainsString($line . "\r\n", $cards->patch($card, $arguments)->serialize());
			}
		}
	}

	/** @return array<string, array{0:string, 1:string}> stored line and reading */
	public static function foreign(): array {
		return [
			'with a time' => ['BDAY;VALUE=DATE-TIME:1980-05-17T03:00:00Z', '1980-05-17'],
			'basic format' => ['BDAY:19800517', '1980-05-17'],
			'vCard 4 without a year' => ['BDAY:--0517', '--05-17'],
			'another placeholder year' => ['BDAY;X-APPLE-OMIT-YEAR=1904:1904-05-17', '--05-17'],
			'text' => ['BDAY;VALUE=TEXT:circa 1800', 'circa 1800'],
		];
	}

	/** @return void a year added or removed swaps the Apple parameter, and '' clears the property */
	public function testChangesAndClears(): void {
		$cards = new ContactCard();
		$card = $cards->parse(ContactsScene::card('u1', 'Maria', 'item1.BDAY;VALUE=DATE;X-APPLE-OMIT-YEAR=1604:1604-05-17'));
		$dated = $cards->patch($card, ['birthday' => '1980-05-17']);
		self::assertStringContainsStringIgnoringCase("item1.BDAY;VALUE=DATE:1980-05-17\r\n", $dated->serialize());
		self::assertSame('--05-17', $cards->item($cards->patch($dated, ['birthday' => '05-17']))['birthday']);
		self::assertStringNotContainsString('BDAY', $cards->patch($card, ['birthday' => ''])->serialize());
	}

	/** @return void vCard 4.0 stores the basic format, without the VALUE and the placeholder year of vCard 3.0 */
	public function testVcardFourUsesTheBasicFormat(): void {
		$cards = new ContactCard();
		$card = $cards->parse("BEGIN:VCARD\r\nVERSION:4.0\r\nUID:u\r\nFN:M\r\nBDAY;VALUE=DATE;X-APPLE-OMIT-YEAR=1604:1604-01-02\r\nEND:VCARD\r\n");
		foreach (['2001-12-25' => ['20011225', '2001-12-25'], '--12-25' => ['--1225', '--12-25'], '1604-12-25' => ['--1225', '--12-25']] as $sent => [$stored, $read]) {
			$after = $cards->patch($card, ['birthday' => $sent]);
			self::assertStringContainsString("\r\nBDAY:" . $stored . "\r\n", $after->serialize());
			self::assertSame($read, $cards->item($cards->parse($after->serialize()))['birthday']);
		}
	}

	/**
	 * @param string $argument text that is no date
	 * @return void
	 */
	#[DataProvider('invalid')]
	public function testRefusesWhatIsNoDate(string $argument): void {
		$this->expectException(ArgumentValidationException::class);
		(new ContactCard())->create(['name' => 'Maria', 'birthday' => $argument], 'u1');
	}

	/** @return list<array{0:string}> refused texts */
	public static function invalid(): array {
		return [['1981-02-29'], ['17/05/1980'], ['--13-01'], ["05-17\n"], ['19800517']];
	}
}
