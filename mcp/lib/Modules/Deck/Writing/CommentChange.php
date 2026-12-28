<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Writing;

use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Confirmation\WriteGate;
use OCA\Mcp\Modules\Deck\Integration\DeckCommentChanges;
use OCA\Mcp\Modules\Deck\Integration\DeckComments;
use OCA\Mcp\Modules\Deck\Integration\DeckGatewayInterface;
use OCA\Mcp\Modules\Deck\Presentation\DeckCommentChangeText;
use OCA\Mcp\Modules\Deck\Presentation\DeckCommentText;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/** Enforces the signed comment plan and reports only a verified native effect. */
final class CommentChange {
	/** @param CommentChangePreparation $preparation Rechecks access and builds signed state.
	 * @param DeckGatewayInterface $gateway Scoped card admission for the receipt.
	 * @param DeckCommentChanges $changes Native mutation and deletion verification.
	 * @param DeckComments $comments Native edit receipt.
	 * @param LoggerInterface $logger Receives exception classes without comment content. */
	public function __construct(
		private CommentChangePreparation $preparation,
		private DeckGatewayInterface $gateway,
		private DeckCommentChanges $changes,
		private DeckComments $comments,
		private LoggerInterface $logger,
	) {}

	/** @param string $tool Edit or delete tool name.
	 * @param array<string,mixed> $arguments Validated arguments and confirmation flags.
	 * @param string $actor Authenticated account.
	 * @return array<string,mixed> Plan or observed write outcome. */
	public function apply(string $tool, array $arguments, string $actor): array {
		$plan = $this->preparation->prepare($tool, $arguments, $actor);
		if (!WriteGate::confirmed($arguments)) {
			return WriteGate::envelope(['name' => $tool], DeckCommentChangeText::display($plan));
		}
		PlanState::require($arguments);
		if (!PlanState::matches($plan[PlanState::ARGUMENT], $arguments)
			|| ($plan['requiresSharedConfirmation'] && ($arguments['confirm_shared'] ?? false) !== true)) {
			throw new PlanChanged(DeckCommentChangeText::display($plan));
		}

		$cardId = $plan['card_id'];
		$id = $plan['comment_id'];
		$message = $plan['message'];
		$receipt = ['confirmed' => true, 'card_id' => $cardId, 'comment_id' => $id];
		try {
			$this->changes->change($cardId, $id, $message);
			if ($this->gateway->cardBoardId($actor, $cardId) !== $plan['board']['id']) {
				throw new RuntimeException('The card moved during the comment change');
			}
			if ($message === null) {
				$this->changes->verifyDeleted($id);
				return $receipt + ['deleted' => true];
			}
			$comment = $this->comments->verify($actor, $cardId, $id, $message, $plan['parent_id']);
			return $receipt + ['untrusted_content' => true, 'comment' => DeckCommentText::comment($comment)];
		} catch (Throwable $error) {
			$this->logger->warning('MCP Deck write not confirmed: {tool} ({exception})', [
				'tool' => $tool, 'exception' => $error::class,
			]);
			return ['confirmed' => false, 'message' => DeckCommentText::unconfirmed()];
		}
	}
}
