<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Writing;

use OCA\Mcp\L10n\Translator;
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


		return $this->write($actor, $plan);
	}

	/** @param string $actor Authenticated account.
	 * @param array<string,mixed> $plan Exact approved change.
	 * @return array<string,mixed> Read-back receipt, even when the native call throws. */
	private function write(string $actor, array $plan): array {
		$cardId = $plan['card_id'];
		$id = $plan['comment_id'];
		$message = $plan['message'];
		$writeError = null;
		try {
			$this->changes->change($actor, $cardId, $id, $message);
		} catch (Throwable $error) {
			$writeError = $error;
			$this->logger->warning('MCP Deck comment change returned an error: {tool} ({exception})', [
				'tool' => $plan['action'], 'exception' => $error::class,
			]);
		}

		try {
			if ($this->gateway->cardBoardId($actor, $cardId) !== $plan['board']['id']) {
				throw new RuntimeException('The card moved during the comment change');
			}
			return $this->readBack($actor, $plan, $writeError !== null);
		} catch (Throwable $error) {
			$this->logger->warning('MCP Deck write not confirmed: {tool} ({exception})', [
				'tool' => $plan['action'], 'exception' => $error::class,
			]);
			return ['confirmed' => false, 'message' => DeckCommentText::unconfirmed()];
		}
	}

	/** @param string $actor Authenticated account.
	 * @param array<string,mixed> $plan Approved state of the readmitted card.
	 * @param bool $writeFailed Whether Deck raised an exception during its one attempt.
	 * @return array<string,mixed> Verified effect or verified unchanged state. */
	private function readBack(string $actor, array $plan, bool $writeFailed): array {
		$cardId = $plan['card_id'];
		$id = $plan['comment_id'];
		$message = $plan['message'];
		$receipt = ['confirmed' => true, 'card_id' => $cardId, 'comment_id' => $id];
		try {
			if ($message === null) {
				$this->changes->verifyDeleted($id);
				$receipt['deleted'] = true;
			} else {
				$comment = $this->comments->verify($actor, $cardId, $id, $message, $plan['parent_id']);
				if ($writeFailed && $message === $plan['before_message']) {
					return $this->unchanged($plan);
				}
				$receipt += ['untrusted_content' => true, 'comment' => DeckCommentText::comment($comment)];
			}
		} catch (\UnexpectedValueException $error) {
			if (!$writeFailed) {
				throw $error;
			}
			$this->comments->verify($actor, $cardId, $id, $plan['before_message'], $plan['parent_id']);
			return $this->unchanged($plan);
		}

		if ($writeFailed) {
			$receipt['warnings'] = [Translator::t('The comment change was saved, but Deck reported an error.')];
		}
		return $receipt;
	}

	/** @param array<string,mixed> $plan State verified unchanged after a native write error.
	 * @return array{confirmed:false,changed:false,message:string} Clear refusal, with the orphan-reply limitation when applicable. */
	private function unchanged(array $plan): array {
		$parentId = $plan['parent_id'];
		$message = $plan['message'] !== null && $parentId !== 0 && $this->changes->parentMissing($parentId)
			? Translator::t('Nothing was changed. Nextcloud cannot edit a reply after its parent comment was deleted.')
			: Translator::t('Nothing was changed. Deck reported an error.');
		return ['confirmed' => false, 'changed' => false, 'message' => $message];
	}
}
