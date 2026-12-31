<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Presentation;

use OCA\Mcp\Mcp\Apps\{ChatAppResources, ToolUi};
use OCA\Mcp\Modules\Mail\Locating\MailMessageScope;
use OCA\Mcp\Modules\Mail\Reading\MailAttachmentPreflight;
use OCA\Mcp\Platform\Text\VisibleText;

/** Projects admitted Mail results for display. The original JSON stays available to the model and legacy clients. */
final class MailView {
	private const KEY = 'mail';
	private const MAX_PREVIEW = 160;

	/** @return ToolUi Shared resource and read-only visibility for message tools. */
	public static function ui(): ToolUi {
		return new ToolUi(ChatAppResources::MAIL_URI, ['model', 'app'], resultKey: self::KEY);
	}

	/**
	 * @param array<string,mixed> $result original answer
	 * @param MailMessageScope $scope admitted folders with their original names
	 * @param list<array<string,mixed>> $rows projected message summaries
	 * @param string|null $nextCursor cursor from the admitted page
	 * @param array{tool:string, arguments:array<string,mixed>} $navigation validated original query to replay with the cursor
	 * @return array<string,mixed> answer with its inbox projection
	 */
	public static function inbox(array $result, MailMessageScope $scope, array $rows, ?string $nextCursor, array $navigation): array {
		unset($navigation['arguments']['sync_before'], $navigation['arguments']['live']);
		return self::attach($result, 'inbox', [
			'folders' => array_map(static fn (array $folder): array => [
				'mailboxId' => $folder['mailboxId'],
				'path' => self::text((string)$folder['mailbox']->getName()),
			], $scope->folders),
			'skippedCount' => count($scope->skipped),
			'messages' => $rows,
			'count' => count($rows),
			'nextCursor' => $nextCursor,
			'navigation' => $navigation,
			'searchText' => self::text($navigation['arguments']['subject'] ?? null),
		]);
	}

	/**
	 * @param array<string,mixed> $result original answer
	 * @param list<array<string,mixed>> $rows projected thread summaries
	 * @param bool $truncated whether the text result was truncated
	 * @return array<string,mixed> answer with its thread projection
	 */
	public static function thread(array $result, array $rows, bool $truncated): array {
		return self::attach($result, 'thread', [
			'messages' => $rows,
			'truncated' => $truncated,
		]);
	}

	/**
	 * @param array<string,mixed> $result original answer
	 * @param array<string,mixed> $card projected header fields
	 * @param array{text:string,truncated:bool,links?:list<array{number:int,url:string}>} $body projected body from the admitted message
	 * @param list<array<string,mixed>> $attachments bounded original attachment metadata sent to the text answer
	 * @param int $attachmentCount total attachments on the admitted message
	 * @return array<string,mixed> answer with its message projection
	 */
	public static function message(array $result, array $card, array $body, array $attachments, int $attachmentCount): array {
		$parts = [];
		foreach ($attachments as $attachment) {
			$id = (string)($attachment['id'] ?? '');
			$name = (string)($attachment['fileName'] ?? '');
			$parts[] = [
				'id' => self::text($id),
				'name' => self::text($name),
				'size' => isset($attachment['size']) ? (int)$attachment['size'] : null,
				'canRequest' => $card['canRequest'] && MailAttachmentPreflight::validId($id) && self::safeTarget($name),
			];
		}
		return self::attach($result, 'message', [
			'message' => $card + [
				'body' => $body,
				'attachments' => $parts,
				'attachmentCount' => $attachmentCount,
			],
		]);
	}

	/**
	 * @param array<string,mixed> $row admitted summary with original header values
	 * @param bool $detail whether to include recipients and the action state for a full message
	 * @return array<string,mixed> display fields shared by lists and the reader
	 */
	public static function summary(array $row, bool $detail = false): array {
		$preview = $detail ? '' : self::text($row['preview']);
		$card = [
			'id' => $row['id'],
			'mailboxId' => $row['mailboxId'],
			'subject' => self::text($row['subject']),
			'from' => self::addresses($row['from']),
			'date' => $row['date'],
			'unread' => $row['unread'],
			'hasAttachments' => $row['hasAttachments'],
			'preview' => mb_strlen($preview) > self::MAX_PREVIEW ? mb_substr($preview, 0, self::MAX_PREVIEW - 1) . '…' : $preview,
		];
		return $detail ? $card + [
			'to' => self::addresses($row['to']),
			'canRequest' => self::safeTarget($row['subject']),
		] : $card;
	}

	/**
	 * @param array{addresses:list<array{name:?string,email:?string}>} $field an admitted address field
	 * @return list<array{name:string,email:string}> plain display values
	 */
	private static function addresses(array $field): array {
		return array_map(static fn (array $address): array => [
			'name' => self::text($address['name']),
			'email' => self::text($address['email']),
		], $field['addresses']);
	}

	/**
	 * @param string|null $value untrusted header or folder text before legacy cleanup
	 * @return string bounded display text with visible markers for invisible controls
	 */
	private static function text(?string $value): string {
		return VisibleText::markControls(mb_substr(mb_scrub($value ?? '', 'UTF-8'), 0, MailRows::MAX_TEXT));
	}

	/**
	 * @param string $value raw target label
	 * @return bool whether the user can act on a target whose label contains no hidden characters
	 */
	private static function safeTarget(string $value): bool {
		return preg_match('/[\\p{C}\\p{Zl}\\p{Zp}\\x{FFFD}]/u', $value) === 0;
	}

	/**
	 * @param array<string,mixed> $result original answer
	 * @param 'inbox'|'thread'|'message' $mode screen to render
	 * @param array<string,mixed> $data view data
	 * @return array<string,mixed> answer carrying the view data for ToolUi
	 */
	private static function attach(array $result, string $mode, array $data): array {
		return $result + ['structuredContent' => [self::KEY => ['mode' => $mode] + $data]];
	}
}
