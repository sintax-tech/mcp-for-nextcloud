<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Presentation;

use OCA\Mcp\Mcp\Apps\{ChatAppResources, ToolUi};
use OCA\Mcp\Modules\Mail\Reading\MailAttachmentPreflight;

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
	 * @param array<string,mixed> $page admitted folders, rows and cursor
	 * @param array{tool:string, arguments:array<string,mixed>} $navigation validated original query to replay with the cursor
	 * @return array<string,mixed> answer with its inbox projection
	 */
	public static function inbox(array $result, array $page, array $navigation): array {
		return self::attach($result, 'inbox', [
			'folders' => array_map(static fn (array $folder): array => [
				'mailboxId' => $folder['mailboxId'],
				'path' => self::text($folder['path']),
			], $page['folders']),
			'skippedCount' => count($page['skippedFolders']),
			'messages' => array_map(self::summary(...), $page['messages']),
			'count' => $page['count'],
			'nextCursor' => $page['nextCursor'],
			'navigation' => $navigation,
		]);
	}

	/**
	 * @param array<string,mixed> $result original answer
	 * @param array<string,mixed> $thread admitted thread summaries and truncation
	 * @return array<string,mixed> answer with its thread projection
	 */
	public static function thread(array $result, array $thread): array {
		return self::attach($result, 'thread', [
			'messages' => array_map(self::summary(...), $thread['messages']),
			'truncated' => $thread['truncated'],
		]);
	}

	/**
	 * @param array<string,mixed> $result original answer
	 * @param array<string,mixed> $row admitted message with bounded body and attachments
	 * @param string $subject original subject, inspected before text cleanup
	 * @param list<array<string,mixed>> $attachments original attachment metadata in the same order as the answer
	 * @return array<string,mixed> answer with its message projection
	 */
	public static function message(array $result, array $row, string $subject, array $attachments): array {
		$canRequest = self::safeTarget($subject);
		$parts = [];
		foreach ($row['attachments'] as $index => $part) {
			$id = (string)($attachments[$index]['id'] ?? '');
			$name = (string)($attachments[$index]['fileName'] ?? '');
			$parts[] = [
				'id' => self::text($part['id']),
				'name' => self::text($part['name']),
				'size' => $part['size'],
				'canRequest' => $canRequest && MailAttachmentPreflight::validId($id) && self::safeTarget($name),
			];
		}
		return self::attach($result, 'message', [
			'message' => self::summary($row) + [
				'to' => self::addresses($row['to']),
				'body' => [
					'text' => self::text($row['body']['text'], multiline: true),
					'truncated' => $row['body']['truncated'],
				],
				'attachments' => $parts,
				'attachmentCount' => $row['attachmentCount'],
				'canRequest' => $canRequest,
			],
		]);
	}

	/**
	 * @param array<string,mixed> $row admitted summary or full message
	 * @return array<string,mixed> display fields shared by lists and the reader
	 */
	private static function summary(array $row): array {
		$preview = self::text($row['preview'] ?? null);
		return [
			'id' => $row['id'],
			'mailboxId' => $row['mailboxId'],
			'subject' => self::text($row['subject']),
			'from' => self::addresses($row['from']),
			'date' => $row['date'],
			'unread' => $row['unread'],
			'hasAttachments' => $row['hasAttachments'],
			'preview' => mb_strlen($preview) > self::MAX_PREVIEW ? mb_substr($preview, 0, self::MAX_PREVIEW - 1) . '…' : $preview,
		];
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
	 * @param string|null $value untrusted plain text from the existing answer
	 * @param bool $multiline whether to keep the line breaks and tabs of the body
	 * @return string display text without controls or Unicode formatting characters
	 */
	private static function text(?string $value, bool $multiline = false): string {
		$pattern = $multiline ? '/[\\p{Cf}\\p{Zl}\\p{Zp}]|[^\\P{Cc}\\n\\t]/u' : '/[\\p{Cc}\\p{Cf}\\p{Zl}\\p{Zp}]/u';
		return preg_replace($pattern, '', mb_scrub($value ?? '', 'UTF-8')) ?? '';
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
