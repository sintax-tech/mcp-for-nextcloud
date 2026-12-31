<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;

/** Renders the source and the copy's fixed effects without exposing settings text or share credentials. */
final class ClonePlan {
	/**
	 * @param array $plan Clone proposal.
	 * @return string Human-readable plan with inert source text.
	 */
	public static function render(array $plan): string {
		$lines = [PlanText::item(Translator::t('Form #%s: %s', [(int)$plan['formId'], self::title($plan['target']['title'], target: true)]))];
		if (!isset($plan['questionId'])) {
			$lines[] = '- ' . PlanText::item(Translator::t('Copy title: %s', [self::title($plan['copyTitle'])]));
			$lines[] = '- ' . Translator::t('Questions: %s', [(int)$plan['questionCount']]);
			$email = $plan['confirmationEmail'];
			$lines[] = $email['enabled'] ? Translator::t('The copy inherits enabled confirmation email settings.')
				: Translator::t('The copy inherits disabled confirmation email settings.');
			if ($email['enabled'] && !$email['allowedByServer']) {
				$lines[] = Translator::t('The administrator has disabled confirmation email delivery.');
			}
			if ($email['enabled'] && !$email['copiesRecipientQuestion']) {
				$lines[] = Translator::t('The copy will have no confirmation email recipient question.');
			}
		} else {
			$lines[] = '- ' . Translator::t('Question #%s: %s', [(int)$plan['questionId'], PlanText::inline($plan['questionText'], 2048)]);
			$lines[] = '- ' . Translator::t('Insertion position: %s', [(int)$plan['position']]);
		}
		if (isset($plan['sourceOwner'])) {
			$lines[] = Translator::t('The source form belongs to %s.', [PlanText::inline($plan['sourceOwner'])]);
		}
		if ($plan['shared'] && isset($plan['questionId'])) {
			$lines[] = $plan['active']
				? Translator::t('People with edit access and people who can respond will see the new question immediately.')
				: Translator::t('People with edit access will see the new question immediately. Respondents will see it when they can respond again.');
		}
		if ($plan['shared']) {
			$lines[] = CloneMessages::confirmShared();
		}
		$lines[] = isset($plan['questionId'])
			? Translator::t('Duplicating the question changes the source form. This plan expires after the copy is made.')
			: Translator::t('Confirming again can create another copy.');
		return implode("\n", [...$lines, ...array_map(PlanText::inline(...), $plan['notes'])]);
	}

	/**
	 * @param string $title Visible source or copy title.
	 * @param bool $target Whether the exact value should be quotable from the card.
	 * @return string Reviewable Markdown with a card marker for lost shaping.
	 */
	private static function title(string $title, bool $target = false): string {
		if (!PlanText::onCard()) {
			return PlanText::identifier($title);
		}
		$shown = PlanText::inline($title, 1200);
		if (!PlanText::isPlain($title) || mb_strlen($title) > 1200) {
			return PlanText::inexact($shown);
		}
		return $target ? PlanText::strongIdentifier($title) : $shown;
	}
}
