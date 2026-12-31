<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Confirmation;

use OCA\Mcp\Platform\Text\VisibleText;

/** The card projection carries only values that were already rendered for the person. */
final class PlanCard {
	/** Optional property added to the existing structured content. */
	public const KEY = 'writeCard';
	/** Maximum number of rows sent to the view, before the envelope size is checked. */
	private const MAX_ROWS = 80;
	/** Maximum UTF-8 bytes kept from one visible value, excluding the ellipsis. */
	public const MAX_CELL_BYTES = 1200;
	/** Maximum serialized size of the row list, excluding the card envelope. */
	private const MAX_ROWS_BYTES = 28000;

	/**
	 * @param string $mode plan or receipt
	 * @param string $title title already shown to the person
	 * @param iterable<array<string, string>> $rows display rows in reading order
	 * @return array{mode:string, title:string, rows:list<array<string, string>>, truncated:bool, omittedRows:int, replyInChat?:true} replyInChat only for a plan whose target or list item was cut, or with a value not shown exactly
	 */
	public static function make(string $mode, string $title, iterable $rows): array {
		$visible = [];
		$truncated = false;
		$unidentified = false;
		$size = 0;
		$omitted = 0;
		foreach ($rows as $row) {
			if ($omitted > 0 || count($visible) === self::MAX_ROWS) {
				$omitted++;
				continue;
			}
			$identifies = $mode === 'plan' && (($row['kind'] ?? '') === 'target' || isset($row[PlanText::ITEM]));
			if ($mode === 'plan' && isset($row[PlanText::INEXACT])) {
				$truncated = $unidentified = true;
			}
			unset($row[PlanText::ITEM], $row[PlanText::INEXACT]);
			foreach ($row as &$value) {
				$value = VisibleText::markControls($value, multiline: true);
				if (strlen($value) > self::MAX_CELL_BYTES) {
					$value = mb_strcut($value, 0, self::MAX_CELL_BYTES, 'UTF-8') . '…';
					$truncated = true;
					$unidentified = $unidentified || $identifies;
				}
			}
			unset($value);
			$size += strlen(WriteCardResult::encode($row)) + 1;
			if ($size > self::MAX_ROWS_BYTES) {
				$omitted++;
				continue;
			}
			$visible[] = $row;
		}
		$title = VisibleText::markControls($title);
		return ['mode' => $mode, 'title' => $title, 'rows' => $visible, 'truncated' => $truncated || $omitted > 0, 'omittedRows' => $omitted]
			+ ($unidentified ? ['replyInChat' => true] : []);
	}

	/**
	 * @param string $body Markdown body before model-only workflow instructions
	 * @param string $tool tool that produced the body
	 * @param list<string> $warnings already rendered warning lines
	 * @param list<string> $calendars already rendered affected calendar labels
	 * @param string $suggestion human-readable alternative calendar, when available
	 * @return \Generator<array<string, string>> rows from the same inputs as the readable text
	 */
	public static function planRows(string $body, string $tool, array $warnings, array $calendars, string $suggestion): \Generator {
		$sections = ['target' => [], 'warning' => [], 'affected' => [], 'safeguard' => [], 'detail' => []];
		foreach (PlanCardRows::body($body, $tool) as $row) {
			$section = array_key_exists($row['kind'], $sections) ? $row['kind'] : 'detail';
			$sections[$section][] = $row;
		}
		foreach ($warnings as $line) {
			$sections['warning'][] = ['kind' => 'warning', 'text' => substr($line, 2)];
		}
		foreach ($calendars as $line) {
			$sections['affected'][] = ['kind' => 'affected', 'text' => substr($line, 2)];
		}
		if ($suggestion !== '') {
			$sections['detail'][] = ['kind' => 'detail', 'text' => $suggestion];
		}
		foreach ($sections as $rows) {
			yield from $rows;
		}
	}
}
