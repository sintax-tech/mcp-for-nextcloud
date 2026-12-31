<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;
use OCA\Mcp\Platform\Text\VisibleText;
use OCP\Share\IShare;

/** Credential-free deletion impact shared by the preview, confirmation and audit envelope. */
final class DeleteFormPlan {
	/**
	 * @param array $state Raw native snapshot retained only for signing.
	 * @return array Inert, bounded public impact.
	 */
	public static function of(array $state): array {
		$form = $state['form'];
		$links = $shares = [];
		foreach ($state['shares'] as $row) {
			if ($row['shareType'] === IShare::TYPE_LINK) {
				$links[] = $row['id'];
				continue;
			}
			$shares[] = SharePlan::row($row) + ['shareId' => $row['id']];
		}
		$instance = ['permitAllUsers' => (bool)($form['access']['permitAllUsers'] ?? false),
			'showToAllUsers' => (bool)($form['access']['showToAllUsers'] ?? false)];
		return ['formId' => $form['id'], 'target' => self::text($form['title']),
			'state' => $state['archived'] ? 'archived' : 'closed', 'permanent' => true, 'trash' => false,
			'shared' => $shares !== [] || $links !== [] || in_array(true, $instance, true),
			'questions' => array_map(static fn (array $q): array => ['questionId' => $q['id'],
				'alreadyDeleted' => $q['order'] === 0] + self::text($q['text']), $state['questions']),
			'shares' => $shares, 'publicLinkIds' => $links, 'instanceAccess' => $instance,
			'linkedResultsFile' => $form['fileId'] !== null];
	}

	/**
	 * @param array $plan Public deletion proposal.
	 * @return string Inert Markdown listing all removed questions and access.
	 */
	public static function render(array $plan): string {
		$state = $plan['state'] === 'archived' ? Translator::t('Archived') : Translator::t('Closed');
		$lines = [
			PlanText::item(Translator::t('Form #%s: %s', [$plan['formId'], self::renderText($plan['target'], target: true)])),
			'- ' . Translator::t('State') . ': ' . $state,
			'',
			Translator::t('Forms permanently deletes this form and its comments. Forms has no trash for forms.'),
			Translator::t('MCP checks for responses immediately before deletion, but a submission already in progress can still race with deletion.'),
		];
		foreach ($plan['questions'] as $question) {
			$text = self::renderText($question);
			$lines[] = '- ' . PlanText::item($question['alreadyDeleted']
				? Translator::t('Previously deleted question #%s: %s', [$question['questionId'], $text])
				: Translator::t('Question #%s: %s', [$question['questionId'], $text]));
		}
		foreach ($plan['shares'] as $share) {
			$lines[] = '- ' . Translator::t('Remove form share #%1$s (%2$s): %3$s.', [
				$share['shareId'], PlanText::inline($share['type']),
				PlanText::inline(self::recipient($share)),
			]);
		}
		foreach ($plan['publicLinkIds'] as $link) {
			$lines[] = '- ' . Translator::t('Revoke public form link #%s.', [$link]);
		}
		if ($plan['questions'] !== [] || $plan['shares'] !== [] || $plan['publicLinkIds'] !== []) {
			$lines[] = '';
		}
		if ($plan['instanceAccess']['permitAllUsers'] || $plan['instanceAccess']['showToAllUsers']) {
			$lines[] = Translator::t('Instance-wide access to this form ends.');
		}
		if ($plan['linkedResultsFile']) {
			$lines[] = Translator::t('The results file stays in Files and is no longer linked to this form.');
		}
		if ($plan['shared']) {
			$lines[] = DeleteFormMessages::shared();
		}
		return implode("\n", $lines);
	}

	/**
	 * @param string $raw Native form title or question text.
	 * @return array{text:string,inexact:bool} Inert text and whether marking changed it.
	 */
	private static function text(string $raw): array {
		$text = VisibleText::markControls($raw, multiline: true);
		return ['text' => $text, 'inexact' => $text !== $raw];
	}

	/**
	 * @param array{text:string,inexact:bool} $item Form title or question label.
	 * @param bool $target Whether the exact value should be quotable from the card.
	 * @return string Reviewable text; inexact card rows cannot be approved from the card.
	 */
	private static function renderText(array $item, bool $target = false): string {
		$text = $item['text'];
		if (!PlanText::onCard()) {
			return PlanText::identifier($text);
		}
		$shown = PlanText::inline($text, 1200);
		return $item['inexact'] || !PlanText::isPlain($text) || mb_strlen($text) > 1200
			? PlanText::inexact($shown) : ($target ? PlanText::strongIdentifier($text) : $shown);
	}

	/**
	 * @param array $share Credential-free native share summary.
	 * @return string Present recipient or a label identifying the removed recipient's share.
	 */
	private static function recipient(array $share): string {
		if (trim($share['displayName'] ?? '') !== '') {
			return $share['displayName'];
		}
		return match ($share['type']) {
			'user' => Translator::t('Account no longer exists (share #%s)', [$share['shareId']]),
			'group' => Translator::t('Group no longer exists (share #%s)', [$share['shareId']]),
			'team' => Translator::t('Team no longer exists (share #%s)', [$share['shareId']]),
			default => Translator::t('Recipient unavailable'),
		};
	}
}
