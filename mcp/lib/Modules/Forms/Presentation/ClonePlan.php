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
		$lines = ['- Form #' . (int)$plan['formId'] . ': ' . PlanText::inline($plan['title'], 2048)];
		if (!isset($plan['questionId'])) {
			$lines[] = '- Questions: ' . (int)$plan['questionCount'];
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
			$lines[] = '- Question #' . (int)$plan['questionId'] . ': ' . PlanText::inline($plan['questionText'], 2048);
			$lines[] = '- Insertion position: ' . (int)$plan['position'];
		}
		if ($plan['shared']) {
			$lines[] = CloneMessages::confirmShared();
		}
		return implode("\n", [...$lines, ...array_map(PlanText::inline(...), $plan['notes'])]);
	}
}
