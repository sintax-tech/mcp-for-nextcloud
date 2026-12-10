<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Creation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Deck\Integration\DeckCommentAudience;
use OCA\Mcp\Modules\Deck\Integration\DeckComments;
use OCA\Mcp\Modules\Deck\Integration\DeckGatewayInterface;
use OCA\Mcp\Modules\Deck\Presentation\DeckCommentText;

/** Builds the exact same approved publication state for preview and confirmation. */
final class CommentPreparation {
	/** Nextcloud Comments' message limit on supported servers. */
	public const MAX_MESSAGE = 1000;

	/** @param DeckGatewayInterface $gateway Scoped card admission.
	 * @param DeckComments $comments Native reply admission and mention parser.
	 * @param DeckCommentAudience $audience Current readership of an admitted board.
	 * @param PlanState $plans Signs caller, message, reply and current audience. */
	public function __construct(
		private DeckGatewayInterface $gateway,
		private DeckComments $comments,
		private DeckCommentAudience $audience,
		private PlanState $plans,
	) {}

	/** @param array<string,mixed> $arguments Validated comment arguments.
	 * @param string $actor Authenticated account.
	 * @return array<string,mixed> Exact comment, parent, board readership, mentions and signature. */
	public function prepare(array $arguments, string $actor): array {
		$cardId = $arguments['card_id'];
		$boardId = $this->gateway->cardBoardId($actor, $cardId);
		$message = trim($arguments['message']);
		if ($message === '' || $message !== DeckCommentText::clean($message)) {
			throw new ArgumentValidationException('Invalid argument: message', 'message',
				Translator::t('enter non-empty text without control or direction-override characters'));
		}
		$replyTo = $arguments['reply_to'] ?? null;
		$this->comments->requireParent($actor, $cardId, $replyTo ?? 0);

		$board = $this->audience->read($actor, $boardId);
		$plan = [
			'action' => CreateCommentHandler::TOOL,
			'card_id' => $cardId,
			'board' => $board,
			'message' => $message,
			'reply_to' => $replyTo,
			'mentions' => $this->comments->mentions($actor, $cardId, $message),
			'requiresSharedConfirmation' => $board['owner'] !== $actor,
		];
		$plan[PlanState::ARGUMENT] = $this->plans->of(CreateCommentHandler::TOOL, $actor, $plan);
		return $plan;
	}
}
