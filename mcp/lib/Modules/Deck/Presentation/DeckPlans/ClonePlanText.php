<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Presentation\DeckPlans;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;
use OCA\Mcp\Modules\Deck\Presentation\DeckCloneMessages;

/** Readable body of the deck_clone_card plan; card, list, board, label and people names stay inert. */
final class ClonePlanText {
	/**
	 * @param array<string,mixed> $plan preview of deck_clone_card
	 * @return string|null plan body, or null when the plan lacks its card or places
	 */
	public function render(array $plan): ?string {
		$card = $plan['card'] ?? null;
		$origin = $plan['origin'] ?? null;
		$destination = $plan['destination'] ?? null;
		if (!is_array($card) || !is_string($card['title'] ?? null) || !is_array($origin) || !is_array($destination)
			|| !is_string($origin['board'] ?? null) || !is_string($destination['board'] ?? null)) {
			return null;
		}
		$lines = [Translator::t('Clone card: **%s**', [PlanText::inline($card['title'])]),
			Translator::t('- From: %s', [$this->place($origin)]),
			Translator::t('- To: %s', [$this->place($destination)])];
		$copied = [Translator::t('title'), Translator::t('description')];
		if (($card['labels'] ?? []) !== []) {
			$copied[] = Translator::t('labels: %s', [implode(', ', array_map(static fn ($label): string => PlanText::inline((string)$label), $card['labels']))]);
		}
		if (($card['assignees'] ?? []) !== []) {
			$copied[] = Translator::t('assignees who can see the copy: %s', [implode(', ', array_map(static fn ($person): string => PlanText::inline((string)$person), $card['assignees']))]);
		}
		if (is_string($card['color'] ?? null)) {
			$copied[] = Translator::t('color %s', [PlanText::inline($card['color'])]);
		}
		$lines[] = Translator::t('- Copied: %s', [implode('; ', $copied)]);
		$lines[] = '- ' . DeckCloneMessages::notCopied();
		foreach ((array)($plan['labelsCreated'] ?? []) as $label) {
			$lines[] = Translator::t('- Label created on the destination board: %s', [PlanText::inline((string)$label)]);
		}
		if (!empty($plan['labelsNeedManage'])) {
			$lines[] = '- ' . DeckCloneMessages::labelsNeedManage();
		}
		if (is_string($card['ownerDisplayName'] ?? null) && !empty($plan['foreignOwner'])) {
			$lines[] = '- ' . DeckCloneMessages::foreignOwner(PlanText::inline($card['ownerDisplayName']));
		}
		if (!empty($plan['colorStep'])) {
			$lines[] = '- ' . DeckCloneMessages::noRollback();
		}
		return implode("\n", $lines);
	}

	/**
	 * @param array<string,mixed> $place list and board of one side
	 * @return string "board / list", inert
	 */
	private function place(array $place): string {
		$list = is_string($place['list'] ?? null) && $place['list'] !== '' ? ' / ' . PlanText::inline($place['list']) : '';
		return PlanText::inline((string)$place['board']) . $list;
	}
}
