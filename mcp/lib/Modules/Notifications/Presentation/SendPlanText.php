<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notifications\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;
use OCA\Mcp\Modules\Notifications\Sending\SendNotificationInput;

/** Readable body of the notifications_send plan; the subject, message and link are model text and stay inert. */
final class SendPlanText {
	/** Static rendering only. */
	private function __construct() {
	}

	/**
	 * @param array<string,mixed> $plan preview of notifications_send
	 * @return string|null plan body, or null when the plan is not one of notifications_send
	 */
	public static function render(array $plan): ?string {
		if (!is_string($plan['message'] ?? null) || !is_string($plan['warning'] ?? null) || !is_string($plan['subject'] ?? null)
			|| !is_string($plan['recipient'] ?? null)) {
			return null;
		}
		$lines = [PlanText::inline($plan['message']), PlanText::inline($plan['warning']),
			Translator::t('Recipient: %s (you).', [PlanText::strong($plan['recipient'])]),
			Translator::t('Title: %s', [PlanText::inline(Translator::t('MCP for Cloud: %s', [$plan['subject']]), SendNotificationInput::SUBJECT_MAX + 40)])];
		if (is_string($plan['body'] ?? null)) {
			$lines[] = Translator::t('Message:');
			$lines[] = PlanText::quote($plan['body'], SendNotificationInput::MESSAGE_MAX);
		}
		if (is_string($plan['link'] ?? null)) {
			$lines[] = Translator::t('Opens: %s', [PlanText::inline($plan['link'], 4000)]);
		}
		return implode("\n", $lines);
	}
}
