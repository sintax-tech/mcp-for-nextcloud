<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;

/** The Markdown of a reply plan: the message answered, then the message sent, as a send plan shows it. */
final class MailReplyPlanRenderer {
	/**
	 * @param array<string, mixed> $plan the plan of {@see \OCA\Mcp\Modules\Mail\Replying\MailReplyPlan}
	 * @return string|null the body, or null when the plan lacks what this renderer needs
	 */
	public function render(array $plan): ?string {
		$answers = $plan['answers'] ?? null;
		$sent = (new MailSendPlanRenderer())->render($plan);
		if (!is_array($answers) || $sent === null) {
			return null;
		}
		$subject = is_string($answers['subject'] ?? null) ? $answers['subject'] : '';
		return Translator::t('Reply to the message %s', [$subject === '' ? PlanText::code((string)($answers['messageId'] ?? '')) : PlanText::strong($subject, 255)])
			. "\n\n" . $sent;
	}
}
