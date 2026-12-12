<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;

/** Markdown lines of the files_set_tag plan, in the user's language. */
final class TaggingPlanText {
	/** Static rendering only. */
	private function __construct() {
	}

	/**
	 * @param array<string, mixed> $plan plan of files_set_tag
	 * @return list<string>|null the lines, or null when the plan lacks the path or the tag name
	 */
	public static function set(array $plan): ?array {
		$path = PlanFormatting::text($plan, 'path');
		$name = PlanFormatting::text(is_array($plan['tag'] ?? null) ? $plan['tag'] : [], 'name');
		if ($path === null || $name === null) {
			return null;
		}
		[$what, $tag] = [PlanFormatting::path($path), PlanText::strongIdentifier($name)];
		$assign = ($plan['change'] ?? null) === 'assign';
		$lists = [
			'- ' . Translator::t('Tags you can see on it now: %s.', [self::names($plan['tags_now'] ?? null)]),
			'- ' . Translator::t('Tags you can see on it after the change: %s.', [self::names($plan['tags_after'] ?? null)]),
		];
		if (($plan['nothing_to_do'] ?? false) === true) {
			return [$assign ? Translator::t('Nothing to do: %s already has the tag %s.', [$what, $tag])
				: Translator::t('Nothing to do: %s does not have the tag %s.', [$what, $tag]), '', ...$lists];
		}
		return [
			$assign ? Translator::t('Add the tag %s to %s.', [$tag, $what]) : Translator::t('Remove the tag %s from %s.', [$tag, $what]),
			'',
			...$lists,
			'- ' . Translator::t('Everyone who can see this item and this tag sees the change.'),
			'- ' . Translator::t('Rules that react to tags, such as automated tagging, access control or rules that remove files after a set time, may act on it.'),
			'- ' . Translator::t('Its content does not change and nothing is deleted.'),
			...PlanConsequences::sharing($plan),
		];
	}

	/**
	 * @param mixed $tags the visible tags of the plan, as {id, name} rows
	 * @return string their names in bold, comma-separated, or the translated "none"
	 */
	private static function names(mixed $tags): string {
		$names = array_map(static fn (array $tag): string => PlanText::strongIdentifier((string)($tag['name'] ?? '')),
			array_values(array_filter(is_array($tags) ? $tags : [], 'is_array')));
		return $names === [] ? Translator::t('none') : implode(', ', $names);
	}
}
