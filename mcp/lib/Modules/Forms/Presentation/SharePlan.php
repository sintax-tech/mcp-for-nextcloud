<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Presentation;

use OCA\Mcp\Mcp\Confirmation\PlanText;
use OCA\Mcp\Platform\Text\VisibleText;
use OCP\Share\IShare;

/** Closed, credential-free Forms ACL projections for plans, receipts, and listings. */
final class SharePlan {
	public const TYPES = ['user' => IShare::TYPE_USER, 'group' => IShare::TYPE_GROUP, 'team' => IShare::TYPE_CIRCLE];

	/** @return array{formId:int,title:string} Form identity and inert display title. */
	public static function target(object $form): array {
		return ['formId' => $form->getId(), 'title' => VisibleText::markControls($form->getTitle())];
	}

	/** @return array<string,mixed> Direct ACL identity and nested permissions. */
	public static function row(array $share): array {
		$type = array_search($share['shareType'], self::TYPES, true);
		$row = ['type' => $type === false ? 'other' : $type, 'permissions' => $share['permissions']];
		if ($type === false) {
			return $row;
		}
		return $row + (isset($share['id']) ? ['shareId' => $share['id']] : [])
			+ ['recipientId' => $share['shareWith'], 'displayName' => VisibleText::markControls($share['displayName'] ?? $share['shareWith'])];
	}

	/** @return string Inert Markdown showing the confirmed change and side effects. */
	public static function render(array $plan): string {
		$lines = [];
		foreach (['action', 'target', 'before', 'after', 'lock', 'noChange'] as $key) {
			$lines[] = '- ' . PlanText::quoted($key) . ': ' . StructurePlanRenderer::value($plan[$key]);
		}
		if (isset($plan['participation'])) {
			$lines[] = '- ' . PlanText::quoted('participation') . ': ' . StructurePlanRenderer::value($plan['participation']);
		}
		foreach ($plan['notes'] as $note) {
			$lines[] = '- ' . PlanText::quoted($note);
		}
		return implode("\n", $lines);
	}
}
