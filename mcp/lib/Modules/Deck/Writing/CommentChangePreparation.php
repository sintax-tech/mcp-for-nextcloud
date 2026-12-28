<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Writing;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Deck\Integration\DeckCommentAudience;
use OCA\Mcp\Modules\Deck\Integration\DeckCommentChanges;
use OCA\Mcp\Modules\Deck\Integration\DeckComments;
use OCA\Mcp\Modules\Deck\Integration\DeckGatewayInterface;
use OCA\Mcp\Modules\Deck\Presentation\DeckCommentText;

/** Rebuilds the exact card, author, audience and text state on both plan and confirmation calls. */
final class CommentChangePreparation {
	/** @param DeckGatewayInterface $gateway Scoped card admission.
	 * @param DeckCommentChanges $changes Author-only comment snapshot.
	 * @param DeckComments $comments Native mention parsing.
	 * @param DeckCommentAudience $audience Current board readership.
	 * @param PlanState $plans Signs the raw state before display formatting. */
	public function __construct(
		private DeckGatewayInterface $gateway,
		private DeckCommentChanges $changes,
		private DeckComments $comments,
		private DeckCommentAudience $audience,
		private PlanState $plans,
	) {}

	/** @param string $tool Edit or delete tool name.
	 * @param array<string,mixed> $arguments Validated tool arguments.
	 * @param string $actor Authenticated account.
	 * @return array<string,mixed> Exact change and approval signature. */
	public function prepare(string $tool, array $arguments, string $actor): array {
		$cardId = $arguments['card_id'];
		$commentId = $arguments['comment_id'];
		$boardId = $this->gateway->cardBoardId($actor, $cardId);
		$before = $this->changes->snapshot($actor, $cardId, $commentId);

		$message = isset($arguments['message']) ? trim($arguments['message']) : null;
		if ($message !== null && ($message === '' || $message !== DeckCommentText::clean($message))) {
			throw new ArgumentValidationException('Invalid argument: message', 'message',
				Translator::t('enter non-empty text without control or direction-override characters'));
		}
		$board = $this->audience->read($actor, $boardId);
		$plan = [
			'action' => $tool,
			'card_id' => $cardId,
			'comment_id' => $commentId,
			'board' => $board,
			'before_message' => $before['message'],
			'parent_id' => $before['parent_id'],
			'message' => $message,
			'mentions' => $message === null ? [] : $this->comments->mentions($actor, $cardId, $message),
			'notified_mentions' => [],
			'untrusted_content' => true,
			'requiresSharedConfirmation' => $board['owner'] !== $actor,
		];
		$plan[PlanState::ARGUMENT] = $this->plans->of($tool, $actor, $plan);
		return $plan;
	}
}
