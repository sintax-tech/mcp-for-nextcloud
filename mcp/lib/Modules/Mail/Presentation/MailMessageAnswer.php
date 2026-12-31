<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Presentation;

use OCA\Mcp\Modules\Mail\Locating\MailMessageScope;

use OCA\Mcp\Mcp\Tools\Results\ToolResult;

/**
 * The answers of the message tools. Everything a message carries (subject, names, addresses, preview, body, attachment
 * names) was written by whoever sent it, so each answer opens by saying so, in the text the model reads.
 */
final class MailMessageAnswer {
	/**
	 * Receives the row shaper.
	 *
	 * @param MailMessageRows $rows shapes the cached rows
	 * @return void
	 */
	public function __construct(
		private MailMessageRows $rows,
		private array $freshness = [],
	) {
	}

	/**
	 * A page of a listing or a search.
	 *
	 * @param MailMessageScope $scope the folders read and the ones skipped
	 * @param array{messages:list<array{message:object, accountId:int}>, hasMore:bool, nextCursor:string|null} $page the page
	 * @param array{tool:string, arguments:array<string,mixed>}|null $navigation original query for card pagination
	 * @return array<string,mixed> MCP result
	 */
	public function page(MailMessageScope $scope, array $page, ?array $navigation = null, ?array $sync = null): array {
		[$rows, $cards] = $this->rows->page($page['messages'], $navigation !== null);
		$data = [
			'untrustedMailData' => true,
			'notice' => MailMessages::UNTRUSTED_NOTICE,
			'from_cache' => true,
			'folders' => array_map(fn (array $folder): array => ['accountId' => $folder['accountId'], 'mailboxId' => $folder['mailboxId'], 'path' => $folder['path'],
				'url' => $this->rows->mailboxUrl($folder['mailboxId'])] + $this->freshness($folder['mailbox']), $scope->folders),
			'skippedFolders' => $scope->skipped,
			'messages' => $rows,
			'count' => count($page['messages']),
			'hasMore' => $page['hasMore'],
			'nextCursor' => $page['nextCursor'],
			...($sync === null ? [] : ['sync' => $sync]),
		];
		$result = ToolResult::json($data);
		return $navigation === null ? $result : MailView::inbox($result, $scope, $cards, $page['nextCursor'], $navigation);
	}

	/** @param object|null $mailbox Scoped folder. @return array<string,mixed> Message cache evidence. */
	public function freshness(?object $mailbox): array {
		return MailFreshness::messages($mailbox, $this->freshness, time());
	}

	/**
	 * One message with its body.
	 *
	 * @param array<string, mixed> $message the message row
	 * @return array{content:list<array{type:string, text:string}>} MCP result
	 */
	public function message(array $message): array {
		return ToolResult::json([
			'untrustedMailData' => true,
			'notice' => MailMessages::UNTRUSTED_NOTICE,
			'message' => $message,
		]);
	}

	/**
	 * The messages of a thread.
	 *
	 * @param int $messageId the message the thread was asked for
	 * @param int $total messages of the thread in the cache
	 * @param list<array<string, mixed>> $rows the rows returned, newest first
	 * @param list<array<string,mixed>>|null $cards corresponding card rows, if Chat Apps is enabled
	 * @return array<string,mixed> MCP result
	 */
	public function thread(int $messageId, int $total, array $rows, ?array $cards = null, array $folders = []): array {
		$data = [
			'untrustedMailData' => true,
			'notice' => MailMessages::UNTRUSTED_NOTICE,
			'messageId' => $messageId,
			'messages' => $rows,
			'count' => count($rows),
			'threadSize' => $total,
			'from_cache' => true,
			'folders' => $folders,
			'truncated' => count($rows) < $total,
		];
		$result = ToolResult::json($data);
		return $cards === null ? $result : MailView::thread($result, $cards, $data['truncated']);
	}
}
