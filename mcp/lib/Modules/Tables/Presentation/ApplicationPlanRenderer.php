<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;

/** Distinguishes quoted targets, item permissions and the native application audience. */
final class ApplicationPlanRenderer {
	/** @param array $plan Reviewed public plan. @return string Safe Markdown for the model and the card. */
	public static function render(array $plan): string {
		$target = self::value($plan['target']['title'], true, $plan['targetInexact']);
		$lines = [PlanText::item(Translator::t('Tables application: %s', [$target]))];
		foreach ($plan['settings'] as $field => $value) {
			$label = match ($field) {
				'name' => Translator::t('Name'),
				'icon' => Translator::t('Icon'),
				'description' => Translator::t('Description'),
			};
			$lines[] = '- ' . PlanText::item($label . ': ' . self::value($value));
		}
		foreach (['added', 'removed', 'updated'] as $change) {
			foreach ($plan[$change] as $item) {
				$label = $item['type'] === 'table' ? Translator::t('Table #%s', [$item['id']]) : Translator::t('View #%s', [$item['id']]);
				if (($item['available'] ?? true) === false) {
					$label .= ': ' . Translator::t('Unavailable');
				} else {
					$label .= ': ' . self::value($item['title'], false, $item['titleInexact']);
					if ($item['otherOwner']) $label .= ' ' . Translator::t('(table owned by someone else)');
				}
				$rights = implode(', ', array_map(self::permission(...), $item['permissions']));
				$lines[] = '- ' . PlanText::item(match ($change) {
					'added' => Translator::t('Add %1$s with %2$s.', [$label, $rights]),
					'removed' => Translator::t('Remove %1$s, which has %2$s through this application.', [$label, $rights]),
					'updated' => Translator::t('Change %1$s permissions from %2$s to %3$s.', [
						$label, implode(', ', array_map(self::permission(...), $item['previousPermissions'])), $rights,
					]),
				});
			}
		}
		$lines[] = '';
		$lines[] = PlanText::item(Translator::t('Application owner: %s', [self::value($plan['audience']['owner'])]));
		foreach ($plan['audience']['recipients'] as $recipient) {
			$type = $recipient['type'] === 'group' ? Translator::t('Group') : Translator::t('User');
			$name = self::value($recipient['id']);
			if ($recipient['label'] !== '' && $recipient['label'] !== $recipient['id']) {
				$name = Translator::t('%1$s (ID: %2$s)', [self::value($recipient['label']), $name]);
			}
			$lines[] = '- ' . PlanText::item($type . ': ' . $name);
		}
		return implode("\n", [...$lines, ...array_map(PlanText::inline(...), $plan['notes']), ...($plan['shared'] ? [ApplicationMessages::shared()] : [])]);
	}

	/** @param string $name Known native action. @return string Human-readable permission. */
	private static function permission(string $name): string {
		return match ($name) {
			'read' => Translator::t('read'),
			'create' => Translator::t('create'),
			'update' => Translator::t('edit'),
			'delete' => Translator::t('delete'),
			'manage' => Translator::t('manage'),
			default => PlanText::inline($name),
		};
	}

	/** @param string $text Inert value. @param bool $target Whether the card can quote it. @param bool $changed Whether control marking changed it. @return string Reviewable rendering. */
	private static function value(string $text, bool $target = false, bool $changed = false): string {
		if (!PlanText::onCard()) return PlanText::identifier($text);
		if ($changed || !PlanText::isPlain($text) || strlen($text) > 1100) return PlanText::inexact(PlanText::inline($text, 1100));
		return $target ? PlanText::strongIdentifier($text) : PlanText::inline($text, 1100);
	}
}
