<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Routines;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\Tests\Integration\Deck\DeckFixture;
use OCA\Mcp\Tests\Integration\Exclusion\ExclusionTestCase;
use OCA\Mcp\Tests\Integration\Mail\MailCellRows;
use OCA\Mcp\Tests\Integration\Mail\MailEndpointTools;
use OCP\IConfig;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

/**
 * routines_create_mail_card over the real Mail and Deck of every CI cell, through the endpoint.
 *
 * Alice reads the seeded "Attachment csv" email of her Mail account and the card lands in a board of the Deck fixture
 * owner that she may edit, so the board has another reader and the shared confirmation applies. The plan writes
 * nothing; the confirmed call saves the attachment as a new file in a folder of this test and creates one card whose
 * description carries the path and the private link of that file. Calling again fails on the taken name and creates
 * no second card; a grant revoked after the plan refuses the whole mail card before the file exists. The email stays
 * as it was in IMAP and in the Mail tables. The board is removed in tearDown; the tool itself never deletes anything.
 */
#[Group('mail')]
final class MailCardTest extends ExclusionTestCase {
	use MailCardAssertions;
	use MailCellRows;
	use MailEndpointTools;

	/** The routine under test. */
	private const TOOL = 'routines_create_mail_card';
	/** The grants the mail card needs: its own and one per step, plus the reads of each app. */
	private const GRANTS = [['routines', 'mailtask'], ['mail', 'read'], ['mail', 'read'], ['mail', 'save_attachments'], ['deck', 'read'], ['deck', 'create']];
	/** cidades.csv of seed-attachments.sh: Latin-1 bytes and CRLF, saved as they are. */
	private const CSV = 'bm9tZTtjaWRhZGUNCkpv4287U+NvIFBhdWxvDQo=';

	/** @var array<string, string|null> raw override of each grant of Alice before the test, null for none */
	private array $before = [];
	/** @var array{boardId: int, stackId: int, owner: string}|null the board this test seeded */
	private ?array $board = null;

	/**
	 * Skips outside the Mail cells, which are all the CI cells; Deck is provisioned in every cell and its fixture never
	 * skips. Seeds the board and grants every step.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		if (getenv('MCP_IT_WITH_MAIL') !== '1') {
			$this->markTestSkipped('Existing disposable Mail cells only');
		}
		$config = Server::get(IConfig::class);
		$policy = Server::get(GrantPolicy::class);
		foreach (self::GRANTS as [$module, $operation]) {
			$values = $config->getUserValueForUsers('mcp', 'grant_' . $module . '_' . $operation, [self::ALICE]);
			$this->before[$module . '.' . $operation] = $values[self::ALICE] ?? null;
			$policy->setGrant(self::ALICE, $module, $operation, true);
		}
		$this->board = DeckFixture::run(DeckFixture::OWNER, 'mail-card-seed');
	}

	/**
	 * Removes the board and restores each grant of Alice as it was, an absent override included.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		try {
			if ($this->board !== null) {
				DeckFixture::run(DeckFixture::OWNER, 'mail-card-cleanup', $this->board);
			}
		} finally {
			foreach ($this->before as $grant => $value) {
				[$module, $operation] = explode('.', $grant, 2);
				if ($value === null) {
					Server::get(PolicyWriter::class)->resetOverride(self::ALICE, $module, $operation);
				} else {
					Server::get(GrantPolicy::class)->setGrant(self::ALICE, $module, $operation, $value === '1');
				}
			}
			parent::tearDown();
		}
	}

	/**
	 * Basic and Bearer: hidden without routines.mailtask; the plan and a call without confirm_shared write nothing; the
	 * confirmed call saves the exact bytes and creates one card that references the file; a second call creates nothing.
	 *
	 * @return void
	 */
	public function testConfirmedMailCardSavesTheFileAndCreatesOneCardThatReferencesIt(): void {
		$account = $this->account(self::ALICE);
		$folder = $this->mailbox($account, 'Attachments');
		$message = $this->subjects($folder)['Attachment csv'];
		$cache = $this->cacheHash($account);
		$probe = $this->imap();
		try {
			$imap = $probe->state();
			$this->makeFolder('home');
			$root = $this->userFolder(self::ALICE);
			$policy = Server::get(GrantPolicy::class);
			foreach (['basic', 'bearer'] as $kind) {
				$policy->setGrant(self::ALICE, 'routines', 'mailtask', false);
				self::assertNotContains(self::TOOL, array_column($this->toolsList($kind), 'name'), $kind);
				$policy->setGrant(self::ALICE, 'routines', 'mailtask', true);
				$listed = array_values(array_filter($this->toolsList($kind), static fn (array $tool): bool => $tool['name'] === self::TOOL));
				self::assertCount(1, $listed, $kind);
				self::assertFalse($listed[0]['annotations']['readOnlyHint'], $kind);

				$client = $this->mcp(self::ALICE, $kind);
				$path = $this->path('home', 'mail-card-' . $kind . '.csv');
				$args = ['message_id' => $message, 'attachment_id' => '2', 'path' => $path, 'stackId' => $this->board['stackId'],
					'title' => 'Mail card ' . $kind . ' ' . $this->run, 'note' => 'Check the cities'];
				$cards = $this->cards();

				$plan = $client->tool(self::TOOL, $args);
				self::assertTrue($plan->ok(), $plan->describe());
				$planned = $plan->structured();
				self::assertSame(self::TOOL, $planned['action']);
				self::assertTrue($planned['board_readers']['readable'], $kind);
				self::assertSame(DeckFixture::OWNER, $planned['board_readers']['owner'], $kind);
				$unshared = $client->tool(self::TOOL, $args + ['confirm' => true, 'plan_state' => $planned['plan_state']]);
				self::assertTrue($unshared->isError(), $unshared->describe());
				self::assertSame(['refused', 'card'], [$unshared->json()['status'], $unshared->json()['refused_at']], $kind);
				self::assertFalse($this->exists(self::ALICE, $path), "$kind: neither the plan nor the refused call saves the file");
				self::assertSame($cards, $this->cards(), "$kind: neither the plan nor the refused call creates a card");

				$args['confirm_shared'] = true;
				$shared = $client->tool(self::TOOL, $args);
				self::assertTrue($shared->ok(), $shared->describe());
				$confirmed = $args + ['confirm' => true, 'plan_state' => $shared->structured()['plan_state']];
				$done = $client->tool(self::TOOL, $confirmed);
				self::assertTrue($done->ok(), $done->describe());
				$receipt = $done->json();
				self::assertSame('completed', $receipt['status'], $done->describe());
				self::assertSame([], $receipt['not_done']);
				[$file, $card] = $receipt['steps'];
				$saved = $root->get(ltrim($path, '/'));
				self::assertSame(base64_decode(self::CSV, true), $saved->getContent(), "$kind: the attachment bytes, as Mail keeps them");
				self::assertSame((int)$saved->getId(), $file['ids']['fileId']);
				self::assertSame(hash('sha256', $saved->getContent()), $file['result']['sha256']);

				$created = array_values(array_diff_key($this->cards(), $cards));
				self::assertCount(1, $created, "$kind: exactly one new card in the list");
				self::assertSame($card['ids']['cardId'], $created[0]['id']);
				self::assertSame($args['title'], $created[0]['title']);
				self::assertSame(self::ALICE, $created[0]['owner'], "$kind: Deck created the card in Alice's session");
				$this->assertReferences($created[0]['description'], $folder, $message, $path, (int)$saved->getId(), $kind);

				// Other bytes in the saved file, so a second save of the same attachment could not pass for "kept".
				$root->get(ltrim($path, '/'))->putContent("sentinel;$kind\r\n");
				$kept = $this->fileState($path);
				$after = $this->cards();
				$again = $client->tool(self::TOOL, $confirmed);
				$this->assertNothingDone($again, "$kind: calling again");
				self::assertSame($kept, $this->fileState($path), "$kind: the taken name is never overwritten");
				self::assertSame($after, $this->cards(), "$kind: calling again creates no second card");
			}
			self::assertSame($imap, $probe->state(), 'The email is not marked read, answered or moved in IMAP');
			self::assertSame($cache, $this->cacheHash($account), 'The Mail tables of the account are unchanged');
		} finally {
			$probe->close();
		}
	}

	/**
	 * A grant of a step revoked between the plan and the confirmation refuses the whole mail card at that step: no file,
	 * no card.
	 *
	 * @return void
	 */
	public function testGrantRevokedAfterThePlanRefusesBeforeAnythingIsWritten(): void {
		$message = $this->subjects($this->mailbox($this->account(self::ALICE), 'Attachments'))['Attachment csv'];
		$this->makeFolder('home');
		$policy = Server::get(GrantPolicy::class);
		$client = $this->mcp(self::ALICE);
		foreach (['file' => ['mail', 'save_attachments'], 'card' => ['deck', 'create']] as $step => [$module, $operation]) {
			$path = $this->path('home', 'mail-card-revoked-' . $step . '.csv');
			$args = ['message_id' => $message, 'attachment_id' => '2', 'path' => $path, 'stackId' => $this->board['stackId'],
				'title' => 'Revoked ' . $step . ' ' . $this->run, 'confirm_shared' => true];
			$cards = $this->cards();
			$plan = $client->tool(self::TOOL, $args);
			self::assertTrue($plan->ok(), $plan->describe());
			$policy->setGrant(self::ALICE, $module, $operation, false);
			try {
				$refused = $client->tool(self::TOOL, $args + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']]);
			} finally {
				$policy->setGrant(self::ALICE, $module, $operation, true);
			}
			self::assertTrue($refused->isError(), $refused->describe());
			self::assertSame(['refused', $step], [$refused->json()['status'], $refused->json()['refused_at']], $refused->describe());
			self::assertFalse($this->exists(self::ALICE, $path), "$step: no file after the refusal");
			self::assertSame($cards, $this->cards(), "$step: no card after the refusal");
		}
	}

	/**
	 * A name taken by another file between the plan and the confirmation stops the mail card before its write: the
	 * other file keeps its id, ETag and bytes, and no card is created.
	 *
	 * @return void
	 */
	public function testNameTakenAfterThePlanKeepsTheOtherFile(): void {
		$message = $this->subjects($this->mailbox($this->account(self::ALICE), 'Attachments'))['Attachment csv'];
		$this->makeFolder('home');
		$client = $this->mcp(self::ALICE);
		$path = $this->path('home', 'mail-card-taken.csv');
		$args = ['message_id' => $message, 'attachment_id' => '2', 'path' => $path, 'stackId' => $this->board['stackId'],
			'title' => 'Taken ' . $this->run, 'confirm_shared' => true];
		$cards = $this->cards();
		$plan = $client->tool(self::TOOL, $args);
		self::assertTrue($plan->ok(), $plan->describe());
		$this->userFolder(self::ALICE)->newFile(ltrim($path, '/'), "other;file\r\n");
		$other = $this->fileState($path);
		$this->assertNothingDone($client->tool(self::TOOL, $args + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']]), 'taken name');
		self::assertSame($other, $this->fileState($path), 'the other file keeps its id, ETag and bytes');
		self::assertSame($cards, $this->cards(), 'no card for a mail card stopped at its file');
	}

	/**
	 * Deck fails right after it stored the card (a listener of Alice's own request throws on CardCreatedEvent): the
	 * receipt stops at the card as uncertain and names it, the saved file stays with its bytes, and the one card Deck
	 * stored is the only one; nothing is retried or removed.
	 *
	 * @return void
	 */
	public function testDeckFailingAfterTheSaveReportsTheFileAndAnUncertainCard(): void {
		$message = $this->subjects($this->mailbox($this->account(self::ALICE), 'Attachments'))['Attachment csv'];
		$this->makeFolder('home');
		$path = $this->path('home', 'mail-card-fault.csv');
		$args = ['message_id' => $message, 'attachment_id' => '2', 'path' => $path, 'stackId' => $this->board['stackId'],
			'title' => 'Fault ' . $this->run, 'confirm_shared' => true];
		$cards = $this->cards();
		$result = MailCardActor::run('card-fault', ['arguments' => $args])['result'];
		self::assertNotTrue($result['isError'] ?? false, 'a receipt after a write is a result, never an error to call again');
		$receipt = json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		self::assertSame(['stopped', 'card'], [$receipt['status'], $receipt['stopped_at']], json_encode($receipt));
		[$file, $card] = $receipt['steps'];
		self::assertSame(['applied', 'uncertain'], [$file['status'], $card['status']]);
		$saved = $this->userFolder(self::ALICE)->get(ltrim($path, '/'));
		self::assertSame(base64_decode(self::CSV, true), $saved->getContent(), 'the saved file stays');
		self::assertSame([(int)$saved->getId(), hash('sha256', $saved->getContent())], [$file['ids']['fileId'], $file['result']['sha256']]);
		$created = array_values(array_diff_key($this->cards(), $cards));
		self::assertCount(1, $created, 'Deck stored the card once; the routine neither retried nor removed it');
		self::assertSame($args['title'], $created[0]['title']);
		self::assertArrayHasKey('cardId', $card['ids'], 'the uncertain card step names the card Deck stored');
		self::assertSame($created[0]['id'], $card['ids']['cardId'], 'the card the receipt names is the one stored');
	}

	/** @return array<int, array{id: int, title: string, owner: string, description: string}> the cards of the seeded list by id, as Deck keeps them */
	private function cards(): array {
		$cards = DeckFixture::run(DeckFixture::OWNER, 'mail-card-cards', $this->board)['cards'];
		return array_column($cards, null, 'id');
	}
}
