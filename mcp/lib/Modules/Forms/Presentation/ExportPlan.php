<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Presentation;

use OCA\Mcp\Mcp\Confirmation\PlanText;

/** Readable export preview, with every destination and audience label rendered inert. */
final class ExportPlan {
	/**
	 * @param array $plan Reviewed export proposal.
	 * @return string Human-readable destination and sharing effects.
	 */
	public static function render(array $plan): string {
		$destination = PlanText::inline($plan['path']);
		$format = PlanText::inline($plan['format']);
		$access = $plan['access'];
		$audience = $plan['audience'];
		$lines = [
			'**Export form responses**',
			'- Destination: ' . $destination,
			'- Format: ' . $format,
			'- Responses: ' . (int)$plan['submissionCount'],
			'- Folder scope: ' . PlanText::inline($access['scope']),
		];
		foreach (['ownerDisplayName' => 'Owner', 'sharedBy' => 'Shared by', 'teamFolder' => 'Team folder'] as $key => $label) {
			if (isset($access[$key])) {
				$lines[] = '- ' . $label . ': ' . PlanText::inline($access[$key]);
			}
		}
		foreach (['users' => 'Accounts', 'mail' => 'Email recipients'] as $key => $label) {
			if ($audience[$key] !== []) {
				$lines[] = '- ' . $label . ': ' . implode(', ', array_map(PlanText::inline(...), $audience[$key]));
			}
		}
		if ($audience['public']) {
			$lines[] = '- Public link holders can access the folder.';
		}
		if ($audience['remote']) {
			$lines[] = '- The folder is shared with accounts on other servers.';
		}
		if (!$audience['fullyEnumerated']) {
			$lines[] = '- The storage may have additional recipients.';
		}
		if ($plan['shared']) {
			$lines[] = '- Shared access needs separate confirmation.';
		}
		$lines[] = PlanText::inline($plan['notice']);
		return implode("\n", $lines);
	}
}
