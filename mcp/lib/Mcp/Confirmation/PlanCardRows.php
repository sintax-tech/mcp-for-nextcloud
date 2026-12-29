<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Confirmation;

use OCA\Mcp\L10n\Translator;

/** Classifies the existing, already masked Markdown lines for display in the card. */
final class PlanCardRows {
	/**
	 * @param string $body readable text from the module renderer
	 * @param string $tool the writing tool name
	 * @return \Generator<array<string, string>> rows in the same order as the fallback text
	 */
	public static function body(string $body, string $tool): \Generator {
		$label = "\x01";
		$patterns = [
			'affected' => [
				Translator::t('The source form belongs to %s.', [$label]),
				Translator::t('People with edit access and people who can respond will see the new question immediately.'),
				Translator::t('People with edit access will see the new question immediately. Respondents will see it when they can respond again.'),
				Translator::t('- Participants: %s', [$label]),
				Translator::t('- Assignee: %s', [$label]),
				Translator::t('- Assignees: %s', [$label]),
				Translator::t('- Invitations: %s', [$label]),
				Translator::t('- Guests removed: %s', [$label]),
				Translator::t('- Shared board of %s.', [$label]),
				Translator::t('Shared board owner: %s', [$label]),
				Translator::t('- Shared calendar *%s* of %s.', [$label, $label]),
				Translator::t('- Shared calendar of %s.', [$label]),
				Translator::t('It is in the team folder %s, so other members see the change.', [$label]),
				Translator::t('It was shared with you by %s, so the change reaches them too.', [$label]),
				Translator::t('To: %s', [$label]),
				Translator::t('Cc: %s', [$label]),
				Translator::t('Bcc: %s', [$label]),
				Translator::t('The address book %s belongs to %s and is shared with you, so the change affects other people.', [$label, $label]),
			],
			'safeguard' => [
				Translator::t('A copy of the current file is saved first in %s.', [$label]),
				Translator::t('You can undo the whole batch afterwards.'),
				Translator::t('The current content is replaced by that version.'),
				Translator::t('A copy of the card (%s) is saved in %s before the deletion; if that copy fails, nothing is deleted.', [$label, $label]),
				Translator::t('A copy of the card is saved in %s before the move; if that copy fails, nothing is moved.', [$label]),
				Translator::t('A copy of the current card is saved in %s before the import; if that copy fails, nothing is changed.', [$label]),
				Translator::t('The card stays there: import the file through Contacts to bring the contact back.'),
				Translator::t('This item belongs to another person who shared it with you, so Nextcloud sends it to the trash bin of the owner. MCP does not check the trash bin of another person, so the destination is not confirmed.'),
				Translator::t('Backup') . ': ' . $label,
				Translator::t('Recoverable') . ': ' . $label,
				Translator::t('Consequence') . ': ' . $label,
			],
			'warning' => [
				PlanText::strong(Translator::t('This message may go to recipients outside your organization, and sending cannot be undone.'), 300),
				Translator::t('Try the trash bin first: Nextcloud tries to move the item to the trash bin and may permanently delete it if that fails, even after the available preventive checks. Recovery is not guaranteed. Grant this permission only if you accept this risk and maintain backups.'),
				Translator::t('Because other people are affected, an extra confirmation of the shared content is needed.'),
			],
			'target' => [
				Translator::t('Send from %s', [$label]),
				Translator::t('Path') . ': ' . $label,
				Translator::t('Destination') . ': ' . $label,
				Translator::t('Subject: %s', [$label]),
			],
		];
		$before = Translator::t('Before: %s', [$label]);
		$after = Translator::t('After: %s', [$label]);
		$cell = self::cellPattern();
		$lead = true;
		$pending = null;
		foreach (explode("\n", $body) as $line) {
			$plain = preg_replace('/\A(\s*(?:- )?)' . PlanText::ITEM . '/', '$1', $line, count: $item);
			$plain = str_replace(PlanText::INEXACT, '', $plain ?? $line, $inexact);
			$row = self::line($plain, $lead, $tool, $patterns, $before, $after, $cell);
			if ($row === null) {
				continue;
			}
			if ($item > 0) {
				$row[PlanText::ITEM] = '';
			}
			if ($inexact > 0) {
				$row[PlanText::INEXACT] = '';
			}
			$lead = false;
			if (isset($pending['before'], $row['after']) && !isset($row['before'])) {
				yield $pending + $row;
				$pending = null;
				continue;
			}
			if ($pending !== null) {
				yield $pending;
				$pending = null;
			}
			if (isset($row['before']) && !isset($row['after'])) {
				$pending = $row;
			} else {
				yield $row;
			}
		}
		if ($pending !== null) {
			yield $pending;
		}
	}

	/**
	 * @param string $line complete line in the fallback text
	 * @param bool $lead whether this is the first visible line
	 * @param string $tool writing tool
	 * @param array<string, list<string>> $patterns known localized templates by category
	 * @param string $before localized before template
	 * @param string $after localized after template
	 * @param string $cell expression describing a spreadsheet change
	 * @return array<string, string>|null a display row, or null for blank lines
	 */
	private static function line(string $line, bool $lead, string $tool, array $patterns, string $before, string $after, string $cell): ?array {
		$text = trim($line);
		if ($text === '') {
			return null;
		}
		if (str_starts_with($text, '>')) {
			return ['kind' => 'quote', 'text' => ltrim(substr($text, 1))];
		}
		if (str_starts_with($text, '### ')) {
			return ['kind' => 'heading', 'text' => substr($text, 4)];
		}
		$list = str_starts_with($text, '- ');
		$text = $list ? substr($text, 2) : $text;
		if (in_array($tool, ['files_edit', 'files_replace', 'files_office_docx_replace', 'files_office_pptx_replace'], true) && $list) {
			if (preg_match(self::pattern($before), $text, $matches) === 1) {
				return ['kind' => 'diff', 'before' => $matches[1]];
			}
			if (preg_match(self::pattern($after), $text, $matches) === 1) {
				return ['kind' => 'diff', 'after' => $matches[1]];
			}
		}
		if ($tool === 'files_office_xlsx_set_cells' && $list && preg_match($cell, $text, $matches) === 1) {
			return ['kind' => 'diff', 'label' => $matches['label'], 'before' => $matches['before'], 'after' => $matches['after']];
		}
		foreach ($patterns as $kind => $templates) {
			foreach ($templates as $template) {
				if (preg_match(self::pattern($template), $text) === 1) {
					return ['kind' => $kind, 'text' => $text];
				}
			}
		}
		return ['kind' => $lead && !$list ? 'target' : ($list ? 'field' : 'detail'), 'text' => $text];
	}

	/** @param string $template translated line with optional placeholder markers @return string anchored regex for that line */
	private static function pattern(string $template): string {
		return '~^' . str_replace("\x01", '(.*)', preg_quote(str_starts_with($template, '- ') ? substr($template, 2) : $template, '~')) . '$~uD';
	}

	/**
	 * Match the renderer's worksheet address and exact delimiters. Ambiguous excerpts are left intact
	 * as a single field so their arrows or quotation marks cannot create a misleading comparison.
	 *
	 * @return string regex matching a cell label and two unambiguous rendered values
	 */
	private static function cellPattern(): string {
		$empty = preg_quote(Translator::t('(empty)'), '~');
		$template = Translator::t('%1$s: %2$s → %3$s', ["\x01", "\x02", "\x03"]);
		return '~^' . strtr(preg_quote($template, '~'), [
			"\x01" => '(?<label>[A-Z]{1,3}[1-9][0-9]{0,6})',
			"\x02" => '(?<before>«[^«»]*»|' . $empty . ')',
			"\x03" => '(?<after>«[^«»]*»|' . $empty . ')',
		]) . '$~uD';
	}
}
