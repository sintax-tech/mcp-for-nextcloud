<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Mail;

use OCP\Server;
use Psr\Log\LoggerInterface;
use RuntimeException;

/** Synthetic incoming messages, cached and changed through Mail and its IMAP client in the disposable actor. */
final class MailReplyFixture {
	/**
	 * @param string $uid fixture account owner, already authenticated by mail-actor.php
	 * @param array<string, mixed> $in seed options, or a fixture message and mutation
	 * @return array<string, mixed> native identities of the fixture or the mutation
	 */
	public static function run(string $uid, array $in): array {
		$accounts = Server::get('OCA\\Mail\\Service\\AccountService')->findByUserId($uid);
		if (count($accounts) !== 1) {
			throw new RuntimeException('The reply fixture needs exactly one disposable account');
		}
		$account = $accounts[0];
		$manager = Server::get('OCA\\Mail\\Service\\MailManager');
		if (($in['flush'] ?? false) === true) {
			// This is the exact worker entry point, not another reply call or a scheduled retry invented by the test.
			Server::get('OCA\\Mail\\Service\\OutboxService')->flush();
			return ['flushed' => true];
		}
		if (isset($in['mutation'])) {
			$message = $manager->getMessage($uid, (int)$in['messageId']);
			$mailbox = $manager->getMailbox($uid, (int)$message->getMailboxId());
			if (!str_starts_with($mailbox->getName(), 'Reply-')) {
				throw new RuntimeException('Only this test\'s reply folders can be changed');
			}
			if ($in['mutation'] === 'move') {
				$destination = $manager->createMailbox($account, $mailbox->getName() . '-moved');
				return ['uid' => $manager->moveMessage($account, $mailbox->getName(), (int)$message->getUid(), $account, $destination->getName()),
					'folder' => $destination->getName()];
			}
			if ($in['mutation'] === 'message-id') {
				// IMAP messages are immutable within a UID generation. Change the cached identity through Mail's mapper;
				// the live envelope keeps its old identity, independently exercising the Message-ID comparison.
				$message->setMessageId('<changed@mcp-it.example>');
				Server::get('OCA\\Mail\\Db\\MessageMapper')->update($message);
				return ['messageId' => $message->getMessageId()];
			}
			if ($in['mutation'] !== 'generation') {
				throw new RuntimeException('Unknown reply fixture mutation');
			}
			$client = Server::get('OCA\\Mail\\IMAP\\IMAPClientFactory')->getClient($account);
			try {
				$name = $mailbox->getName();
				$before = $client->status($name, \Horde_Imap_Client::STATUS_UIDVALIDITY)['uidvalidity'];
				$client->renameMailbox($name, $name . '-previous');
				// Dovecot bases new UIDVALIDITY on the clock. Preserve the old folder and wait for a distinct generation.
				usleep(1_100_000);
				$client->createMailbox($name);
				$client->append($name, [['data' => self::raw((string)$message->getMessageId(), 'desk@example.com')]]);
				return ['before' => (string)$before, 'after' => (string)$client->status($name, \Horde_Imap_Client::STATUS_UIDVALIDITY)['uidvalidity']];
			} finally {
				$client->logout();
			}
		}
		$token = bin2hex(random_bytes(8));
		$parent = $in['parent'] ?? "<reply-$token@mcp-it.example>";
		$recipient = $in['recipient'] ?? 'desk@example.com';
		if (preg_match('/^<reply-[a-f0-9]{16}@mcp-it\.example>$/D', $parent) !== 1
			|| !in_array($recipient, ['desk@example.com', 'drop@example.com', 'quota@example.com'], true)) {
			throw new RuntimeException('Only synthetic reply fixture headers are allowed');
		}
		$folders = [];
		foreach (["Reply-$token", "Reply-$token-outside", 'Sent', 'Drafts'] as $name) {
			$folders[$name] = str_starts_with($name, 'Reply-') ? $manager->createMailbox($account, $name)
				: Server::get('OCA\\Mail\\Db\\MailboxMapper')->find($account, $name);
		}
		$client = Server::get('OCA\\Mail\\IMAP\\IMAPClientFactory')->getClient($account);
		$messages = [];
		try {
			foreach ($folders as $name => $folder) {
				$client->append($name, [['data' => self::raw($parent, $recipient)]]);
				Server::get('OCA\\Mail\\Service\\Sync\\ImapToDbSynchronizer')->sync(
					$account, $client, $folder, Server::get(LoggerInterface::class), force: true);
				$matches = array_values(array_filter(Server::get('OCA\\Mail\\Db\\MessageMapper')->findByMessageId($account, $parent),
					static fn (object $message): bool => (int)$message->getMailboxId() === (int)$folder->getId()));
				if (count($matches) !== 1) {
					throw new RuntimeException('The reply message was not cached exactly once');
				}
				$messages[$name] = ['id' => (int)$matches[0]->getId(), 'uid' => (int)$matches[0]->getUid(), 'mailboxId' => (int)$folder->getId()];
			}
		} finally {
			$client->logout();
		}
		return ['accountId' => (int)$account->getId(), 'parent' => $parent, 'source' => "Reply-$token",
			'outside' => "Reply-$token-outside", 'messages' => $messages];
	}

	/**
	 * @param string $parent synthetic Message-ID
	 * @param string $recipient synthetic Reply-To controlling the existing SMTP sink
	 * @return string incoming message only; outgoing replies are always composed by Mail's Outbox
	 */
	private static function raw(string $parent, string $recipient): string {
		return "From: Carol <carol@example.com>\r\nReply-To: $recipient\r\nTo: alice@example.com, team@example.org\r\n"
			. "Cc: carol@example.com, copy@example.com, ALICE@example.com\r\nBcc: original-hidden@example.org\r\n"
			. "Subject: Reply native fixture\r\nDate: Fri, 20 Nov 2026 10:00:00 +0000\r\nMessage-ID: $parent\r\n"
			. "References: <ancestor@mcp-it.example>\r\nIn-Reply-To: <ancestor@mcp-it.example>\r\n\r\nOriginal unquoted body.\r\n";
	}
}
