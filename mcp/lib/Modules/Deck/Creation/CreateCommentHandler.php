<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Creation;

use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Confirmation\WriteGate;
use OCA\Mcp\Modules\Deck\AbstractHandler;
use OCA\Mcp\Modules\Deck\Failures\DeckUnconfirmedException;
use OCA\Mcp\Modules\Deck\Integration\DeckComments;
use OCA\Mcp\Modules\Deck\Integration\DeckGatewayInterface;
use OCA\Mcp\Modules\Deck\Presentation\DeckCommentText;
use OCA\Mcp\Modules\Deck\Reading\ListCommentsHandler;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/** Posts a comment once after revalidating approval and verifies the returned identity from storage. */
final class CreateCommentHandler extends AbstractHandler {
	public const TOOL = 'deck_create_comment';

	/** @param DeckGatewayInterface $gateway Scoped native card admission.
	 * @param LoggerInterface $logger Deck failure logger.
	 * @param DeckComments $comments Native publication and observed receipt.
	 * @param CommentPreparation $preparation Rebuilds the signed approval state. */
	public function __construct(
		DeckGatewayInterface $gateway,
		LoggerInterface $logger,
		private DeckComments $comments,
		private CommentPreparation $preparation,
	) {
		parent::__construct($gateway, $logger);
	}

	/** @param array<string,mixed> $arguments Validated comment arguments and confirmation.
	 * @param string $userId Authenticated caller.
	 * @return array<string,mixed> Standard MCP result with a verified receipt or an uncertain outcome. */
	public function handle(array $arguments, string $userId): array {
		return $this->run(function () use ($arguments, $userId): array {
			$plan = $this->preparation->prepare($arguments, $userId);
			if (!WriteGate::confirmed($arguments)) {
				return WriteGate::envelope(['name' => self::TOOL], $plan);
			}
			PlanState::require($arguments);
			if (!PlanState::matches($plan[PlanState::ARGUMENT], $arguments)
				|| ($plan['requiresSharedConfirmation'] && ($arguments['confirm_shared'] ?? false) !== true)) {
				throw new PlanChanged($plan);
			}
			if ($this->gateway->cardBoardId($userId, $plan['card_id']) !== $plan['board']['id']) {
				throw new PlanChanged($this->preparation->prepare($arguments, $userId));
			}
			return $this->publish($userId, $plan);
		});
	}

	/** @param string $actor Authenticated account.
	 * @param array<string,mixed> $plan Fresh and approved publication state.
	 * @return array<string,mixed> Verified comment, attributed only by the returned native ID.
	 * @throws DeckUnconfirmedException On a save or read-back failure, since the save may already have happened. */
	private function publish(string $actor, array $plan): array {
		$cardId = $plan['card_id'];
		$replyTo = $plan['reply_to'] ?? 0;
		try {
			$id = $this->comments->create($actor, $cardId, $plan['message'], $replyTo);
			if ($this->gateway->cardBoardId($actor, $cardId) !== $plan['board']['id']) {
				throw new RuntimeException('The comment card moved during publication');
			}
			$comment = $this->comments->verify($actor, $cardId, $id, $plan['message'], $replyTo);
		} catch (Throwable $error) {
			throw new DeckUnconfirmedException(ListCommentsHandler::TOOL, $error);
		}
		return ['confirmed' => true, 'card_id' => $cardId, 'untrusted_content' => true, 'comment' => DeckCommentText::comment($comment)];
	}

	/** @return string Tool name for failure logging. */
	protected function toolName(): string {
		return self::TOOL;
	}
}
