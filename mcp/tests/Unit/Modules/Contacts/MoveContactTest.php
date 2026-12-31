<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Contacts;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Contacts\ContactsModule;
use OCA\Mcp\Modules\Contacts\Tools\MoveContact;
use OCA\Mcp\Tests\Integration\Compat\LegacyCatalogContract;
use OCA\Mcp\Tests\Unit\Tools\Contacts\ContactsScene;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** contacts_move_contact: backup, create and check in the destination, then remove; every failure says where the contact is. */
final class MoveContactTest extends TestCase {
	private ContactsScene $scene;
	private ContactsModule $module;
	private string $original;

	/** @return void alice's books and the writable one bob shares with alice */
	protected function setUp(): void {
		$this->scene = new ContactsScene($this);
		$this->module = $this->scene->module();
		$this->original = $this->scene->contacts->cards[1]['c1.vcf']['data'];
	}

	/** @return void the tool needs the edit and the create grant, and no grant of its own */
	public function testNeedsTheEditAndTheCreateGrant(): void {
		require_once __DIR__ . '/../../../Integration/Compat/LegacyCatalogContract.php';
		$definition = MoveContact::definition();
		self::assertSame(LegacyCatalogContract::CONTACTS_TOOLS_1_8_0, [$definition->name => $definition->operation]);
		self::assertSame(['contacts', 'edit', ['create']], [$definition->module, $definition->operation, $definition->grantAllOf]);
	}

	/** @return void the plan names both books, the owner of the shared one and the backup, and writes nothing */
	public function testThePlanWritesNothing(): void {
		$plan = $this->module->preview('contacts_move_contact', self::arguments(), 'alice');
		self::assertSame(['Contatos', 'Equipe'], [$plan['addressbook']['name'], $plan['target_addressbook']['name']]);
		self::assertSame(['bob'], array_column($plan['shared'], 'owner'));
		self::assertSame([], $this->scene->contacts->log);
		self::assertSame([], $this->scene->saves);
		$body = (string)$this->module->renderPlan('contacts_move_contact', $plan);
		foreach (['Maria Souza', 'Contatos', 'Equipe', 'Bob Silva', 'MCP backups/Contacts/Contatos'] as $said) {
			self::assertStringContainsString($said, $body);
		}
	}

	/** @return void every shared book of the move has its own notice */
	public function testBothSharedBooksAreNamed(): void {
		$this->scene->contacts->books[0]['ownerPrincipal'] = 'principals/users/carla';
		$plan = $this->module->preview('contacts_move_contact', self::arguments(), 'alice');
		$body = (string)$this->module->renderPlan('contacts_move_contact', $plan);
		self::assertStringContainsString('Carla Souza', $body);
		self::assertStringContainsString('Bob Silva', $body);
	}

	/** @return void the card arrives byte for byte, UID included, after the backup and before the removal */
	public function testMovesTheCardUnchanged(): void {
		$receipt = $this->move();
		self::assertTrue($receipt['moved']);
		self::assertFalse($receipt['in_both_addressbooks']);
		self::assertSame('c1', $receipt['uid']);
		self::assertSame(['put team/c1.vcf', 'delete personal/c1.vcf'], $this->scene->contacts->log);
		self::assertSame($this->original, $this->scene->contacts->cards[2]['c1.vcf']['data']);
		self::assertArrayNotHasKey('c1.vcf', $this->scene->contacts->cards[1]);
		self::assertSame([$this->original], array_column($this->scene->saves, 'vcard'));
		self::assertSame($this->scene->contacts->cards[2]['c1.vcf']['etag'], $receipt['etag']);
	}

	/**
	 * @param array<string, mixed> $arguments arguments that change the call
	 * @return void
	 */
	#[DataProvider('refused')]
	public function testRefusalsWriteNothing(array $arguments): void {
		$before = $this->scene->contacts->state();
		try {
			$this->move($arguments);
			self::fail('moved');
		} catch (ToolFailure) {
			self::assertSame($before, $this->scene->contacts->state());
			self::assertSame([], $this->scene->saves);
		}
	}

	/** @return array<string, array{0:array<string, mixed>}> calls that must not write */
	public static function refused(): array {
		$users = '/remote.php/dav/addressbooks/users/';
		return [
			'read-only destination' => [['target_addressbook' => ContactsScene::READ_ONLY]],
			'read-only source' => [['addressbook' => ContactsScene::READ_ONLY, 'uri' => 'r1.vcf']],
			'hidden destination' => [['target_addressbook' => $users . 'bob/personal/']],
			'accounts catalog' => [['target_addressbook' => $users . 'alice/z-server-generated--system/']],
			'same book' => [['target_addressbook' => ContactsScene::PERSONAL]],
			'stale ETag' => [['etag' => '"old"']],
			'shared book not acknowledged' => [['confirm_shared' => false]],
			'missing contact' => [['uri' => 'none.vcf']],
		];
	}

	/** @return void a destination that has the UID, or an object with that name, refuses at the plan */
	public function testADuplicateInTheDestinationIsRefused(): void {
		foreach (['outro.vcf' => 'c1', 'c1.vcf' => 'outro'] as $uri => $uid) {
			$scene = new ContactsScene($this);
			$scene->contacts->plant(2, $uri, ContactsScene::card($uid, 'Maria', 'NOTE:x'));
			try {
				$scene->module()->preview('contacts_move_contact', self::arguments(), 'alice');
				self::fail('planned over ' . $uri);
			} catch (ToolFailure $refusal) {
				self::assertStringContainsString('already has this contact', $refusal->getMessage());
			}
		}
	}

	/** @return void without a backup nothing is created or removed */
	public function testAFailedBackupMovesNothing(): void {
		$this->scene->backupFails = true;
		try {
			$this->move();
			self::fail('moved without a backup');
		} catch (\RuntimeException) {
			self::assertSame([], $this->scene->contacts->log);
		}
	}

	/** @return void a contact another client edits during the backup stays where it is */
	public function testAnEditDuringTheBackupStopsTheMove(): void {
		$this->scene->duringBackup = fn () => $this->scene->contacts->plant(1, 'c1.vcf', ContactsScene::card('c1', 'Outra', 'NOTE:x'));
		try {
			$this->move();
			self::fail('moved a newer edit');
		} catch (\OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure $refusal) {
			self::assertSame(ToolFailure::CONFLICT, $refusal->getMessage(), 'the refusal is the same, marked because the copy stays');
		}
		self::assertSame([], $this->scene->contacts->log);
	}

	/** @return void a removal that fails leaves both, says so and is not retried */
	public function testAFailedRemovalSaysTheContactIsInBothBooks(): void {
		$this->scene->contacts->onDelete = static fn () => throw new ToolFailure(ToolFailure::FORBIDDEN, 403);
		$receipt = $this->move();
		self::assertFalse($receipt['moved']);
		self::assertSame(['source_not_removed', true], [$receipt['outcome'], $receipt['in_both_addressbooks']]);
		self::assertStringContainsString('now in both address books', $receipt['message']);
		self::assertSame(['put team/c1.vcf', 'delete personal/c1.vcf'], $this->scene->contacts->log);
		self::assertSame($this->original, $this->scene->contacts->cards[1]['c1.vcf']['data']);
		self::assertSame($this->original, $this->scene->contacts->cards[2]['c1.vcf']['data']);
	}

	/** @return void a removal that took effect before failing is a finished move */
	public function testARemovalThatFailedAfterTakingEffectIsAMove(): void {
		$this->scene->contacts->onDelete = function (): never {
			unset($this->scene->contacts->cards[1]['c1.vcf']);
			throw new \RuntimeException('Unexpected CardDAV status');
		};
		self::assertTrue($this->move()['moved']);
	}

	/**
	 * @param string $from text of the original
	 * @param string $to what the destination stored instead
	 * @return void
	 */
	#[DataProvider('differences')]
	public function testACopyThatDiffersKeepsTheOriginal(string $from, string $to): void {
		$this->scene->contacts->plant(1, 'c1.vcf', ContactsScene::card('c1', 'Ana', "N:Dias,Silva;Ana;;;\nTEL;TYPE=CELL:1"));
		$this->scene->contacts->onStore = static function (string $vcard) use ($from, $to): string {
			self::assertStringContainsString($from, $vcard);
			return str_replace($from, $to, $vcard);
		};
		$receipt = $this->move();
		self::assertSame(['copy_differs', false, true], [$receipt['outcome'], $receipt['moved'], $receipt['in_both_addressbooks']]);
		self::assertStringContainsString('is not identical', $receipt['message']);
		self::assertSame(['put team/c1.vcf'], $this->scene->contacts->log);
		self::assertArrayHasKey('c1.vcf', $this->scene->contacts->cards[1]);
	}

	/** @return array<string, array{0:string, 1:string}> a change of the stored copy */
	public static function differences(): array {
		return [
			'a list became one text' => ['N:Dias,Silva', 'N:Dias\\,Silva'],
			'a lost property' => ["TEL;TYPE=CELL:1\r\n", ''],
			'an added property' => ['END:VCARD', "NOTE:x\r\nEND:VCARD"],
			'another parameter' => ['TYPE=CELL', 'TYPE=HOME'],
			'an unreadable card' => ['END:VCARD', ''],
		];
	}

	/** @return void a copy that cannot be read back is never reported as two contacts, and the original stays */
	public function testACopyThatCannotBeReadIsUncertain(): void {
		$this->scene->contacts->onRead = fn (int $book) => $book === 2 && $this->scene->contacts->log !== []
			? throw new \RuntimeException('database gone') : null;
		$this->assertUncertain(['put team/c1.vcf'], $this->move());
	}

	/** @return void a server error after the copy was stored gives a receipt with the backup, and nothing is removed */
	public function testAServerErrorOnTheCreationIsUncertain(): void {
		$this->scene->contacts->afterStore = static fn () => throw new ToolFailure('Unexpected error', 503);
		$this->assertUncertain(['put team/c1.vcf'], $this->move());
		self::assertSame($this->original, $this->scene->contacts->cards[1]['c1.vcf']['data']);
		self::assertSame($this->original, $this->scene->contacts->cards[2]['c1.vcf']['data']);
	}

	/** @return void a server error that left nothing behind is uncertain too: the server may still finish */
	public function testAServerErrorWithoutACopyIsUncertain(): void {
		$this->scene->contacts->onStore = static fn () => throw new ToolFailure('Unexpected error', 503);
		$this->assertUncertain(['put team/c1.vcf'], $this->move());
		self::assertArrayHasKey('c1.vcf', $this->scene->contacts->cards[1]);
	}

	/** @return void a creation the server refused, with nothing in the destination, stays a refusal */
	public function testARefusedCreationIsAnError(): void {
		$this->scene->contacts->onStore = static fn () => throw new ToolFailure(ToolFailure::FORBIDDEN, 403);
		$this->expectExceptionMessage(ToolFailure::FORBIDDEN);
		$this->move();
	}

	/**
	 * @param string $card contact in an old format
	 * @return void
	 */
	#[DataProvider('oldFormats')]
	public function testAnOldFormatIsRefusedBeforeAnything(string $card): void {
		$this->scene->contacts->plant(1, 'c1.vcf', $card);
		foreach ([fn () => $this->module->preview('contacts_move_contact', self::arguments(), 'alice'), fn () => $this->move()] as $call) {
			try {
				$call();
				self::fail('accepted');
			} catch (ToolFailure $refusal) {
				self::assertStringContainsString('old vCard format', $refusal->getMessage());
			}
		}
		self::assertSame([[], []], [$this->scene->contacts->log, $this->scene->saves]);
	}

	/** @return array<string, array{0:string}> cards that cannot be compared with certainty */
	public static function oldFormats(): array {
		return [
			'vCard 2.1' => [str_replace('VERSION:3.0', 'VERSION:2.1', ContactsScene::card('c1', 'Ana', 'N:Dias;Ana;;;'))],
			'quoted-printable note' => [ContactsScene::card('c1', 'Ana', 'NOTE;ENCODING=QUOTED-PRINTABLE:ol=C3=A1')],
			'encoding without its name' => [ContactsScene::card('c1', 'Ana', 'NOTE;QUOTED-PRINTABLE:ol=C3=A1')],
			'base64 text' => [ContactsScene::card('c1', 'Ana', 'NOTE;ENCODING=b:b2k=')],
		];
	}

	/** @return void the base64 of a photo is no old format */
	public function testAPhotoMoves(): void {
		$this->scene->contacts->plant(1, 'c1.vcf', ContactsScene::card('c1', 'Ana', 'PHOTO;ENCODING=b;TYPE=JPEG:/9j/4AAQ'));
		self::assertTrue($this->move()['moved']);
	}

	/** @return void a removal that failed without a way to read the source is uncertain too */
	public function testARemovalThatCannotBeCheckedIsUncertain(): void {
		$this->scene->contacts->onDelete = static fn () => throw new \RuntimeException('Unexpected CardDAV status');
		$this->scene->contacts->onRead = fn (int $book) => $book === 1 && count($this->scene->contacts->log) === 2
			? throw new \RuntimeException('database gone') : null;
		$this->assertUncertain(['put team/c1.vcf', 'delete personal/c1.vcf'], $this->move());
	}

	/**
	 * @param list<string> $writes requests the server received
	 * @param array<string, mixed> $receipt receipt of the confirmed move
	 * @return void
	 */
	private function assertUncertain(array $writes, array $receipt): void {
		self::assertNotEmpty($receipt['backupPath']);
		self::assertSame(['uncertain', false, null], [$receipt['outcome'], $receipt['moved'], $receipt['in_both_addressbooks']]);
		self::assertStringContainsString('could not be confirmed', $receipt['message']);
		self::assertStringNotContainsString('both address books', $receipt['message']);
		self::assertSame($writes, $this->scene->contacts->log);
	}

	/** @return void names in the structured plan are display text; paths and identifiers stay exact */
	public function testThePlanMarksHiddenCharactersInNames(): void {
		$this->scene->contacts->books[0]['displayName'] = "Con\u{202E}tatos";
		$this->scene->contacts->books[1]['displayName'] = "Equi\u{202E}pe";
		$plan = $this->module->preview('contacts_move_contact', self::arguments(), 'alice');
		self::assertSame(["Con\u{FFFD}tatos", "Equi\u{FFFD}pe", "Equi\u{FFFD}pe"],
			[$plan['addressbook']['name'], $plan['target_addressbook']['name'], $plan['shared'][0]['resource']]);
		self::assertStringNotContainsString("\u{202E}", $plan['shared'][0]['message']);
		self::assertSame([ContactsScene::PERSONAL, ContactsScene::TEAM], [$plan['addressbook']['path'], $plan['target_addressbook']['path']]);
	}

	/** @return void a server that only folds, reorders and stamps the card does not stop the move */
	public function testAReformattedCopyIsAccepted(): void {
		$this->scene->contacts->onStore = static fn (string $vcard): string => str_replace(["FN:Maria", 'END:VCARD'], ["fn:Ma\r\n ria", "PRODID:-//x\r\nEND:VCARD"], $vcard);
		self::assertTrue($this->move()['moved']);
	}

	/**
	 * @param array<string, mixed> $changes arguments that replace the confirmed ones
	 * @return array<string, mixed> receipt of the confirmed move
	 */
	private function move(array $changes = []): array {
		$result = $this->module->call('contacts_move_contact', $changes + ['confirm' => true, 'confirm_shared' => true] + self::arguments(), 'alice');
		return json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
	}

	/** @return array<string, mixed> the contact of alice that goes to the book bob shares */
	private static function arguments(): array {
		return ['addressbook' => ContactsScene::PERSONAL, 'uri' => 'c1.vcf', 'target_addressbook' => ContactsScene::TEAM];
	}
}
