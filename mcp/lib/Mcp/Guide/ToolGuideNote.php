<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Guide;

/** A behaviour note that only applies when at least one of its tools is available. */
final readonly class ToolGuideNote {
	/**
	 * @param list<string> $tools Tool names the note applies to
	 * @param string $text English guidance for the caller
	 * @param bool $requiresChatApps whether the note describes a chat view
	 */
	public function __construct(private array $tools, private string $text, private bool $requiresChatApps = false) {}

	/**
	 * @param list<string|self> $notes The module's notes
	 * @param list<array<string,mixed>> $definitions The visible tools this guide response covers
	 * @param bool $chatApps Whether this guide response can describe chat views
	 * @return list<string> The notes the guide can show
	 */
	public static function visible(array $notes, array $definitions, bool $chatApps = false): array {
		$visible = [];
		$names = array_column($definitions, 'name');
		foreach ($notes as $note) {
			if (is_string($note)) {
				$visible[] = $note;
			} elseif ((!$note->requiresChatApps || $chatApps) && array_intersect($note->tools, $names) !== []) {
				$visible[] = $note->text;
			}
		}
		return $visible;
	}

	/**
	 * @param list<string> $notes Visible behaviour notes
	 * @return list<string> Lines of the Markdown section, empty when there are no notes
	 */
	public static function section(array $notes): array {
		if ($notes === []) {
			return [];
		}
		return ['', 'Behaviour notes', '', ...array_map(static fn (string $note): string => '- ' . $note, $notes), ''];
	}
}
