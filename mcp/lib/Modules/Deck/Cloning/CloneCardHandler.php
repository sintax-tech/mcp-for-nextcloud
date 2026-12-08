<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Cloning;

use Closure;
use OCA\Mcp\Modules\Deck\Integration\CardColors;
use OCA\Mcp\Modules\Deck\Integration\CardCriteria;
use OCA\Mcp\Modules\Deck\Integration\CardFormatter;
use OCA\Mcp\Modules\Deck\Integration\DeckGatewayInterface;
use OCA\Mcp\Modules\Deck\Presentation\DeckCloneMessages;
use Psr\Log\LoggerInterface;

/**
 * Backs deck_clone_card (#64) in two native writes without rollback.
 *
 * First Deck's own clone, untouched (origin read, destination edit, title, description, labels, eligible assignees,
 * owner of the original). Then, only when the original has a color, the copy gets that color through the same native
 * update deck_edit_card uses. A failure of the second write leaves the copy without the color, reported and never
 * retried or deleted. The receipt is read back from Deck and compares the copy with the original.
 */
final class CloneCardHandler extends \OCA\Mcp\Modules\Deck\AbstractHandler {
	/** MCP tool name this handler serves. */
	public const TOOL = 'deck_clone_card';

	/**
	 * @param DeckGatewayInterface $gateway scoped Deck gateway, the only door to the Deck app
	 * @param LoggerInterface $logger receives tool name and exception class on failure
	 * @param CardFormatter $formatter the copy as the card reads answer it
	 * @param Closure(string):bool $granted whether the caller holds one deck operation of this app, read again now
	 */
	public function __construct(
		DeckGatewayInterface $gateway,
		LoggerInterface $logger,
		private CardFormatter $formatter,
		private Closure $granted,
	) {
		parent::__construct($gateway, $logger);
	}

	/**
	 * @param array<string,mixed> $arguments cardId, the optional stackId and confirm_shared
	 * @param string $userId authenticated caller
	 * @return array<string,mixed> MCP result with the receipt read back
	 */
	public function handle(array $arguments, string $userId): array {
		return $this->run(function () use ($arguments, $userId): array {
			$source = CloneSource::read($this->gateway, $userId, (int)$arguments['cardId']);
			$source->requireGrants($this->granted);
			$stackId = isset($arguments['stackId']) ? (int)$arguments['stackId'] : $source->stackId;
			$confirmation = $this->confirmShared($arguments, $userId, $this->gateway->cardOwnership($userId, $source->id))
				?? $this->confirmShared($arguments, $userId, $this->gateway->stackOwnership($userId, $stackId));
			if ($confirmation !== null) {
				return $confirmation;
			}
			$warnings = [];
			$probable = false;
			$clone = $this->afterApproximateWrite(
				fn () => $this->gateway->cloneCard($userId, $source->id, $stackId),
				// The copy belongs to the owner of the original; only an own card can be found again by likeness.
				fn () => $source->owner === $userId ? $this->gateway->findCreatedCard($userId, $stackId, $source->title, [$source->id])
					: throw new \RuntimeException('clone of a card owned by somebody else cannot be found by likeness'),
				$warnings,
				$probable,
			);
			if ($probable) {
				return ['confirmed' => 'probable'] + $this->formatter->card($clone) + ['warnings' => $warnings];
			}
			$colorApplied = $source->color === null ? null : $this->applyColor($userId, $clone, $source->color, $warnings);
			return $this->receipt($userId, (int)$clone->getId(), $source, $colorApplied, $warnings);
		});
	}

	/**
	 * Second write: the color of the original, through the update deck_edit_card uses, keeping every other field.
	 *
	 * @param string $userId authenticated caller
	 * @param object $clone the copy Deck answered
	 * @param string $color color of the original
	 * @param list<string> $warnings receives the warning when the color could not be set
	 * @return bool whether the copy has the color now
	 */
	private function applyColor(string $userId, object $clone, string $color, array &$warnings): bool {
		try {
			if (!($this->granted)('edit')) {
				throw new \RuntimeException('deck.edit was revoked after the clone');
			}
			$card = CardColors::with($this->gateway->cardState($userId, (int)$clone->getId()), $color);
			$this->gateway->updateCard($userId, $card, (string)$card->getTitle(), (string)$card->getDescription(), null);
			$applied = CardColors::of($this->gateway->cardState($userId, (int)$clone->getId())) === $color;
		} catch (\Throwable $error) {
			$this->logger->warning('MCP Deck clone kept without its color ({exception})', ['exception' => $error::class]);
			$applied = false;
		}
		if (!$applied) {
			$warnings[] = DeckCloneMessages::clonedWithoutColor();
		}
		return $applied;
	}

	/**
	 * @param string $userId authenticated caller
	 * @param int $cloneId the copy
	 * @param CloneSource $source the original as read before the clone
	 * @param bool|null $colorApplied null when the original has no color
	 * @param list<string> $warnings warnings so far
	 * @return array<string,mixed> the copy read back, compared with the original
	 */
	private function receipt(string $userId, int $cloneId, CloneSource $source, ?bool $colorApplied, array $warnings): array {
		$copy = $this->gateway->findCard($userId, $cloneId);
		$titles = array_column(CardColors::labels($copy), 'title');
		$missingLabels = array_values(array_diff($source->labelTitles(), $titles));
		$missingAssignees = array_values(array_diff($source->assignees, CardCriteria::assignedUids($copy)));
		if ($missingLabels !== []) {
			$warnings[] = DeckCloneMessages::labelsMissing();
		}
		if ($missingAssignees !== []) {
			$warnings[] = DeckCloneMessages::assigneesMissing();
		}
		return ['cloned' => true, 'originId' => $source->id] + $this->formatter->cardWithLabels($copy)
			+ ['colorApplied' => $colorApplied, 'missingLabels' => $missingLabels, 'missingAssignees' => $missingAssignees]
			+ ($warnings === [] ? [] : ['warnings' => $warnings]);
	}

	/** @return string the read tool named when a write cannot be confirmed */
	protected function readWith(): string {
		return 'deck_list_cards';
	}

	/** @return string the tool this handler serves */
	protected function toolName(): string {
		return self::TOOL;
	}
}
