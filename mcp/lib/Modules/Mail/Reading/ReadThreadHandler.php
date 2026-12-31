<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Reading;

use OCA\Mcp\Modules\Mail\Presentation\MailMessageAnswer;
use OCA\Mcp\Modules\Mail\Integration\MailMessageGateway;
use OCA\Mcp\Modules\Mail\Locating\MailMessageLocator;
use OCA\Mcp\Modules\Mail\Presentation\MailMessageRows;
use OCA\Mcp\Modules\Mail\MailUnavailableException;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/**
 * Backs `mail_read_thread`: the messages of the conversation one message belongs to, as the Mail app threaded them in
 * its cache, within that message's account, newest first and without bodies. A message the Mail app has not threaded
 * is a conversation of its own.
 */
final class ReadThreadHandler {
	/** MCP tool name this handler serves. */
	public const TOOL = 'mail_read_thread';

	/** Messages returned when the caller sends no limit. */
	public const DEFAULT_LIMIT = 50;

	/** Largest number of messages accepted. */
	public const MAX_LIMIT = 200;

	/**
	 * Receives the locator, the Mail boundary and the shapers.
	 *
	 * @param MailMessageLocator $locator message id to the user's own message, folder and account
	 * @param MailMessageGateway $messages the thread of the Mail app
	 * @param MailMessageRows $rows shapes the cached rows
	 * @param MailMessageAnswer $answer the untrusted answer envelope
	 * @return void
	 */
	public function __construct(
		private MailMessageLocator $locator,
		private MailMessageGateway $messages,
		private MailMessageRows $rows,
		private MailMessageAnswer $answer,
	) {
	}

	/**
	 * Reads the thread of one message.
	 *
	 * @param array<string, mixed> $arguments validated tool arguments: message_id, limit
	 * @param string $userId authenticated user UID
	 * @param bool $chatApps whether to include the thread card
	 * @return array<string,mixed> MCP result
	 * @throws ToolFailure when the message is not the user's
	 * @throws MailUnavailableException when Mail is not available for the user
	 */
	public function handle(array $arguments, string $userId, bool $chatApps = false): array {
		$found = $this->locator->locate($userId, (int)$arguments['message_id']);
		$message = $found['message'];
		$account = $found['account'];
		$root = (string)($message->getThreadRootId() ?? '');
		$thread = $root === '' ? [$message] : $this->messages->thread($userId, $account, $root);
		usort($thread, static fn (object $a, object $b): int => [(int)$b->getSentAt(), (int)$b->getId()] <=> [(int)$a->getSentAt(), (int)$a->getId()]);
		$limit = (int)($arguments['limit'] ?? self::DEFAULT_LIMIT);
		$accountId = (int)$account->getId();
		$messageId = (int)$message->getId();
		$items = array_map(static fn (object $item): array => ['message' => $item, 'accountId' => $accountId], array_slice($thread, 0, $limit));
		[$rows, $cards] = $this->rows->page($items, $chatApps);
		$folders = [];
		foreach ($items as $item) {
			$id = (int)$item['message']->getMailboxId();
			$folders[$id] ??= ['mailboxId' => $id] + $this->answer->freshness($id === (int)$found['mailbox']->getId() ? $found['mailbox'] : $this->messages->mailbox($userId, $id));
		}
		return $this->answer->thread($messageId, count($thread), $rows, $chatApps ? $cards : null, array_values($folders));
	}
}
