<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\News\Reading;

use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\News\Integration\NewsGateway;
use OCA\Mcp\Modules\News\NewsRefusal;
use OCA\Mcp\Modules\News\Presentation\NewsMessages;
use OCA\Mcp\Modules\News\Presentation\NewsText;

/** Reads a single News article with neutralized metadata and a bounded plain-text body. */
final class ReadItemHandler {
	public const TOOL = 'news_read_item';

	/** @param NewsGateway $gateway Native News V2 gateway. */
	public function __construct(private NewsGateway $gateway) {
	}

	/**
	 * @param array<string, mixed> $arguments Validated item_id and optional max_chars.
	 * @param string $userId Authenticated Nextcloud user UID.
	 * @return array{content: list<array{type:string, text:string}>} Neutralized item payload.
	 * @throws NewsRefusal When the article does not exist or News fails unexpectedly.
	 */
	public function handle(array $arguments, string $userId): array {
		$item = $this->gateway->readItem($userId, (int)$arguments['item_id']);
		$body = NewsText::body($item['body'], (int)($arguments['max_chars'] ?? NewsText::MAX_CHARS));
		return ToolResult::json([
			'untrustedNewsData' => true,
			'notice' => NewsMessages::UNTRUSTED_NOTICE,
			'item' => [
				'id' => $item['id'],
				'feedId' => $item['feedId'],
				'feedTitle' => NewsText::label($item['feedTitle']) ?? '',
				'folderId' => $item['folderId'],
				'title' => NewsText::label($item['title']),
				'author' => NewsText::label($item['author']),
				'pubDate' => NewsText::isoDate($item['pubDate']),
				'url' => NewsText::safeUrl($item['url']),
				'unread' => $item['unread'],
				'starred' => $item['starred'],
				'body' => $body['text'],
				'truncated' => $body['truncated'],
				'totalChars' => $body['totalChars'],
			],
		]);
	}
}
