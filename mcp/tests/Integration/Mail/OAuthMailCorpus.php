<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Mail;

use OCA\Mail\IMAP\IMAPClientFactory;
use OCA\Mail\Service\AccountService;
use OCP\Server;
use PHPUnit\Framework\Assert;

/** Copies existing synthetic native IMAP sources into the private OAuth mailbox; no MIME/header composition. */
final class OAuthMailCorpus {
	/** Only static fixture seeding, before the OAuth operation's baseline. */
	private function __construct() {
	}

	/**
	 * The parent Message-ID has copies in Reading/Archive/Sent/Drafts for the native reply side effects; CSV stays part 2.
	 * @param string $uid Disposable OAuth actor whose account receives these fixture bytes.
	 * @param int $accountId Its native account id, already created by OAuthMailFixture.
	 * @param ImapProbe $target Native observer of that actor's private IMAP namespace.
	 * @return void Source EXAMINE/BODY.PEEK must leave Alice's native state exactly unchanged.
	 */
	public static function seed(string $uid, int $accountId, ImapProbe $target): void {
		Assert::assertMatchesRegularExpression('/^mcp-it-gen-[a-f0-9]{12}$/D', $uid);
		$source = new ImapProbe((string)getenv('MCP_IT_IMAP_HOST'), (int)getenv('MCP_IT_IMAP_PORT'), 'alice', (string)getenv('MCP_IT_IMAP_PASSWORD'));
		$client = null;
		try {
			$sourceBefore = $source->state();
			$targetBefore = $target->state();
			foreach (['Reading', 'Attachments'] as $folder) {
				if (!isset($targetBefore[$folder])) {
					$target->create($folder);
				}
			}
			$parentUid = array_search('<thread-start@mcp-it.example>', $source->messageIds('Reading'), true);
			$csvUid = array_search('<Attachment-csv@mcp-it.example>', $source->messageIds('Attachments'), true);
			Assert::assertIsInt($parentUid, 'The existing synthetic thread parent must be present');
			Assert::assertIsInt($csvUid, 'The existing synthetic CSV message must be present');
			$parent = $source->raw('Reading', $parentUid);
			$csv = $source->raw('Attachments', $csvUid);
			Assert::assertNotSame('', $parent);
			Assert::assertNotSame('', $csv);
			$account = Server::get(AccountService::class)->find($uid, $accountId);
			$client = Server::get(IMAPClientFactory::class)->getClient($account, false);
			foreach (['Reading', 'Archive', 'Sent', 'Drafts'] as $folder) {
				$uids = $client->append($folder, [['data' => $parent, 'flags' => []]]);
				Assert::assertGreaterThan(0, (int)$uids->current(), 'Native APPEND must return a fixture UID');
			}
			$uids = $client->append('Attachments', [['data' => $csv, 'flags' => []]]);
			Assert::assertGreaterThan(0, (int)$uids->current());
			Assert::assertSame($sourceBefore, $source->state(), 'Source fixtures stay unchanged; only the private mailbox is seeded');
		} finally {
			try {
				$client?->logout();
			} finally {
				$source->close();
			}
		}
	}
}
