<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Collectives\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Batch\BatchPlan;
use OCA\Mcp\Mcp\Confirmation\PlanText;

/** The readable Markdown of a Collectives plan; the complete plan stays in structuredContent. */
final class CollectivesPlanRenderer {
	/**
	 * @param string $tool tool name
	 * @param array<string, mixed> $plan the plan of that tool
	 * @return string|null the Markdown body, or null for the generic one
	 */
	public function render(string $tool, array $plan): ?string {
		try {
			$lines = match ($tool) {
				'collectives_create' => [Translator::t('Create page **%s** under *%s*.', [PlanText::inline((string)$plan['page_title']), PlanText::inline((string)$plan['parent']['title'])])],
				'collectives_edit' => [Translator::t('Change page **%s** (%s): %d bytes now, %d after; the diff is in the plan.',
					[PlanText::inline((string)$plan['page']['title']), PlanText::inline((string)$plan['mode']), (int)$plan['bytes_before'], (int)$plan['bytes_after']])],
				'collectives_attach_file' => [Translator::t('Attach **%s** to page **%s** (%d bytes).',
					[PlanText::identifier((string)$plan['name']), PlanText::identifier((string)$plan['page']['title']), (int)$plan['size']]),
					'- ' . Translator::t('From') . ': ' . PlanText::identifier((string)$plan['source_path']), ...self::folder($plan)],
				'collectives_attach_files' => [Translator::t('Attach %1$d files to page **%2$s** (%3$d bytes).',
					[(int)$plan['count'], PlanText::identifier((string)$plan['page']['title']), (int)$plan['total_size']]), ...self::files($plan), ...self::folder($plan)],
				'collectives_move' => [Translator::t('Move page **%s** under *%s* as **%s**.', [PlanText::inline((string)$plan['page']['title']),
					PlanText::inline((string)$plan['to']['parent_title']), PlanText::inline((string)$plan['to']['title'])])],
				'collectives_create_collective' => [Translator::t('Create collective **%s** with a new team owned by you.', [PlanText::inline((string)$plan['name'])])],
				'collectives_add_member' => [Translator::t('Add **%s** to collective *%s*.', [PlanText::inline((string)$plan['target']['display_name']), PlanText::inline((string)$plan['collective']['name'])])],
				'collectives_set_member_level' => [Translator::t('Change the level of **%s** in collective *%s* to %s.', [PlanText::inline((string)$plan['member']['display_name']),
					PlanText::inline((string)$plan['collective']['name']), PlanText::inline((string)$plan['level'])])],
				'collectives_remove_member' => [Translator::t('Remove **%s** from collective *%s*.', [PlanText::inline((string)$plan['member']['display_name']), PlanText::inline((string)$plan['collective']['name'])])],
				default => null,
			};
		} catch (\Throwable) {
			return null;
		}
		if ($lines === null) {
			return null;
		}
		foreach ((array)($plan['notices'] ?? []) as $notice) {
			$lines[] = '- ' . PlanText::inline((string)$notice, 400);
		}
		return $lines[0] . "\n\n" . implode("\n", array_slice($lines, 1));
	}

	/** @param array<string, mixed> $plan plan of a list of attachments @return list<string> one line per file, in order */
	private static function files(array $plan): array {
		return BatchPlan::lines($plan, static fn (array $item): string => Translator::t('**%1$s** from %2$s (%3$d bytes)',
			[PlanText::identifier((string)$item['name']), PlanText::identifier((string)$item['source_path']), (int)$item['size']]));
	}

	/** @param array<string, mixed> $plan plan of one or more attachments @return list<string> a line when the copies also create the attachment folder */
	private static function folder(array $plan): array {
		return $plan['creates_attachment_folder'] === true ? ['- ' . Translator::t('The page has no attachment folder yet. It will be created.')] : [];
	}
}
