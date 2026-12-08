<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;

/** Displays before/after tag names as inert text; generic confirmation renders the warnings. */
final class MailTagPlanRenderer {
	/** @param array<string,mixed> $plan Tag preview. @return string|null Human-readable approval body. */
	public function render(array $plan): ?string {
		if (!isset($plan['target']) || !is_array($plan['before'] ?? null) || !is_array($plan['after'] ?? null)) { return null; }
		$names = static fn (array $tags): string => implode(', ', array_map(static fn (array $tag): string => PlanText::inline((string)$tag['name']) . ' (' . PlanText::code((string)$tag['id']) . ')', $tags)) ?: '—';
		return implode("\n", [
			Translator::t('Message: %s', [PlanText::strong((string)$plan['target']['subject'])]) . ' (' . PlanText::code((string)$plan['target']['messageId']) . ')',
			Translator::t('Tags before: %s', [$names($plan['before'])]),
			Translator::t('Tags after: %s', [$names($plan['after'])]),
		]);
	}
}
