<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;

/** Readable export preview, with every destination and audience label rendered inert. */
final class ExportPlan {
	/**
	 * @param array $plan Reviewed export proposal.
	 * @return string Human-readable destination and sharing effects.
	 */
	public static function render(array $plan): string {
		$destination = PlanText::inline($plan['path'], 2048);
		$format = PlanText::inline($plan['format']);
		$access = $plan['access'];
		$audience = $plan['audience'];
		$lines = [
			'- ' . Translator::t('Destination') . ': ' . $destination,
			'- ' . Translator::t('Format') . ': ' . $format,
			'- ' . Translator::t('Responses') . ': ' . (int)$plan['submissionCount'],
			'- ' . Translator::t('Folder scope') . ': ' . PlanText::inline($access['scope']),
		];
		foreach (['ownerDisplayName' => Translator::t('Owner'), 'sharedBy' => Translator::t('Shared by'), 'teamFolder' => Translator::t('Team folder')] as $key => $label) {
			if (isset($access[$key])) {
				$lines[] = '- ' . $label . ': ' . PlanText::inline($access[$key]);
			}
		}
		foreach (['users' => [Translator::t('Accounts'), 'userCount'], 'mail' => [Translator::t('Email recipients'), 'mailCount']] as $key => [$label, $count]) {
			if ($audience[$count] > 0) {
				$names = $audience[$key] === [] ? '' : ' — ' . implode(', ', array_map(PlanText::inline(...), $audience[$key]));
				$remaining = $audience[$count] - count($audience[$key]);
				$more = $names !== '' && $remaining > 0 ? ' ' . ResultsMessages::audienceMore($remaining) : '';
				$lines[] = '- ' . $label . ': ' . (int)$audience[$count] . $names . $more;
			}
		}
		if ($audience['public']) {
			$lines[] = '- ' . Translator::t('Public link holders can access the folder.');
		}
		if ($audience['remote']) {
			$lines[] = '- ' . Translator::t('The folder is shared with accounts on other servers.');
		}
		if (!$audience['fullyEnumerated'] && $access['scope'] !== 'personal') {
			$lines[] = '- ' . Translator::t('The storage may have additional recipients.');
		}
		if ($plan['shared']) {
			$lines[] = '- ' . Translator::t('Shared access needs separate confirmation.');
		}
		$lines[] = PlanText::inline($plan['notice']);
		return implode("\n", $lines);
	}
}
