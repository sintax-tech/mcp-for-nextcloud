<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Presentation;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Confirmation\PlanText;
use OCA\Mcp\Modules\Forms\Editing\EditValues;
use OCA\Mcp\Modules\Forms\Settings\SettingsInput;
use OCA\Mcp\Platform\Text\VisibleText;

/** Signs the exact settings snapshot and renders only the authorized proposal. */
final class SettingsPlan {
	public function __construct(private PlanState $tokens) {}

	/** @return array<string,mixed> Inert plan and token bound to actor, request and native snapshot. */
	public function of(string $tool, int $id, string $actor, string $version, ?string $transition, array $patch, array $state): array {
		$fields = array_fill_keys([...array_keys($patch), 'state'], true);
		if ($tool === SettingsInput::EMAIL) {
			$fields += array_fill_keys(['confirmationEmailSubject', 'confirmationEmailBody', 'confirmationEmailEnabled', 'confirmationEmailQuestionId'], true);
		}
		$plan = [
			'action' => $tool, 'target' => ['formId' => $id, 'title' => VisibleText::markControls($state['known']['title'])],
			'before' => self::visible(array_intersect_key($state['known'], $fields)),
			'after' => self::visible(array_intersect_key($state['after'], $fields)),
			'shared' => $state['shared'], 'noChange' => $state['changes'] === [],
			'notes' => $state['notes'], 'notice' => FormsMessages::NOTICE,
			'lock' => ['nativeDurationSeconds' => 900, 'obtainedByPreview' => false],
		];
		if ($state['recipientText'] !== null) {
			$plan['recipientQuestionText'] = VisibleText::markControls($state['recipientText']);
		}
		if ($state['count'] !== null) {
			$plan['currentResponseCount'] = $state['count'];
		}
		$plan[PlanState::ARGUMENT] = $this->tokens->of($tool, $actor, EditValues::canonical([$version, $id, $transition, $patch, $state['fingerprint']]));
		if (strlen(self::render($plan)) > 131072) {
			throw new ToolFailure(EditMessages::limit());
		}
		return $plan;
	}

	/** @return string Whole rendered plan, with sanitized display fields and complete before/after values. */
	public static function render(array $plan): string {
		$lines = [];
		foreach (['action', 'target', 'before', 'after', 'recipientQuestionText', 'currentResponseCount', 'shared', 'lock', 'noChange'] as $key) {
			if (array_key_exists($key, $plan)) {
				$lines[] = '- ' . PlanText::quoted($key) . ': ' . StructurePlanRenderer::value($plan[$key]);
			}
		}
		foreach ($plan['notes'] as $note) {
			$lines[] = '- ' . PlanText::quoted($note);
		}
		return implode("\n", $lines);
	}

	/** @return array<string,mixed> Model-facing values with technical fields preserved. */
	public static function visible(array $fields): array {
		if (isset($fields['state'])) {
			$fields['state'] = SettingsInput::STATE_NAMES[$fields['state']] ?? $fields['state'];
		}
		foreach (['opens', 'expires'] as $key) {
			if (isset($fields[$key])) {
				$fields[$key] = $fields[$key] === 0 ? SettingsMessages::noDate() : gmdate(DATE_RFC3339, $fields[$key]);
			}
		}
		return VisibleText::fields($fields, ['title', 'confirmationEmailSubject'], ['description', 'submissionMessage', 'confirmationEmailBody']);
	}
}
