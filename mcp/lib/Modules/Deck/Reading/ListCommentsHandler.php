<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Reading;

use OCA\Mcp\Modules\Deck\AbstractHandler;
use OCA\Mcp\Modules\Deck\Integration\DeckComments;
use OCA\Mcp\Modules\Deck\Integration\DeckGatewayInterface;
use OCA\Mcp\Modules\Deck\Presentation\DeckCommentText;
use Psr\Log\LoggerInterface;

/** Lists comments after the normal Deck card admission, without exposing any other card or parent. */
final class ListCommentsHandler extends AbstractHandler {
	public const TOOL = 'deck_list_comments';
	public const DEFAULT_LIMIT = 20;
	public const MAX_LIMIT = 100;
	public const MAX_OFFSET = 10000;

	/** @param DeckGatewayInterface $gateway Scoped native card admission.
	 * @param LoggerInterface $logger Deck failure logger.
	 * @param DeckComments $comments Ordered native comments for an admitted card. */
	public function __construct(DeckGatewayInterface $gateway, LoggerInterface $logger, private DeckComments $comments) {
		parent::__construct($gateway, $logger);
	}

	/** @param array<string,mixed> $arguments Validated card ID and pagination.
	 * @param string $userId Authenticated caller.
	 * @return array<string,mixed> Standard MCP result with the next offset when a further page is available. */
	public function handle(array $arguments, string $userId): array {
		return $this->run(function () use ($arguments, $userId): array {
			$cardId = $arguments['card_id'];
			$this->gateway->cardBoardId($userId, $cardId);
			$page = $this->comments->page($userId, $cardId, $arguments['limit'] ?? self::DEFAULT_LIMIT, $arguments['offset'] ?? 0);
			$page['comments'] = array_map(DeckCommentText::comment(...), $page['comments']);
			$page['offset_limit_reached'] = $page['next_offset'] !== null && $page['next_offset'] > self::MAX_OFFSET;
			if ($page['offset_limit_reached']) {
				$page['next_offset'] = null;
			}
			return ['card_id' => $cardId, 'order' => 'created_at desc, id desc', 'untrusted_content' => true] + $page;
		});
	}

	/** @return string Tool name for failure logging. */
	protected function toolName(): string {
		return self::TOOL;
	}
}
