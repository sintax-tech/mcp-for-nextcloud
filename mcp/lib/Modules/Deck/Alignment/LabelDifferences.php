<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Alignment;

/** Indexes exact titles and conservative lookalikes, without selecting a lookalike for writing. */
final class LabelDifferences {
	/** Static comparison only. */
	private function __construct() {}

	/** @param list<array<string,mixed>> $source Reference labels. @param list<array<string,mixed>> $target Destination labels.
	 * @return list<array<string,mixed>> One comparison per reference label, then every unmatched destination label. */
	public static function between(array $source, array $target): array {
		$exact = $folded = $sourceFolded = $sourceExact = $used = $result = [];
		foreach ($source as $label) {
			$name = ':' . $label['title'];
			$sourceExact[$name] = ($sourceExact[$name] ?? 0) + 1;
			$key = self::fold($label['title']);
			$sourceFolded[$key] = ($sourceFolded[$key] ?? 0) + 1;
		}
		foreach ($target as $label) {
			$exact[':' . $label['title']][] = $label;
			$folded[self::fold($label['title'])][] = $label;
		}
		foreach ($source as $label) {
			$key = self::fold($label['title']);
			$hits = $exact[':' . $label['title']] ?? [];
			$near = $folded[$key] ?? [];
			if (count($hits) === 1 && $sourceExact[':' . $label['title']] === 1) {
				$status = $hits[0]['color'] === $label['color'] ? 'same' : 'different_color';
			} elseif ($near !== [] || $sourceFolded[$key] > 1) {
				$status = 'similar';
				$hits = $near;
			} else {
				$status = 'missing';
			}
			foreach ($hits as $hit) {
				$used[$hit['id']] = true;
			}
			$result[] = ['status' => $status, 'reference' => $label, 'matches' => $hits];
		}
		foreach ($target as $label) {
			if (!isset($used[$label['id']])) {
				$result[] = ['status' => 'extra', 'reference' => null, 'matches' => [$label]];
			}
		}
		return $result;
	}

	/** @param string $title Exact native name. @return string Comparison-only key, never passed to Deck. */
	private static function fold(string $title): string {
		$lower = mb_convert_case($title, MB_CASE_FOLD);
		if (class_exists(\Normalizer::class)) {
			$lower = \Normalizer::normalize($lower, \Normalizer::FORM_D) ?: $lower;
		} else {
			$lower = strtr($lower, ["\u{00E1}"=>"a","\u{00E0}"=>"a","\u{00E2}"=>"a","\u{00E4}"=>"a","\u{00E3}"=>"a","\u{00E5}"=>"a","\u{00E7}"=>"c","\u{00E9}"=>"e","\u{00E8}"=>"e","\u{00EA}"=>"e","\u{00EB}"=>"e",
				"\u{00ED}"=>"i","\u{00EC}"=>"i","\u{00EE}"=>"i","\u{00EF}"=>"i","\u{00F1}"=>"n","\u{00F3}"=>"o","\u{00F2}"=>"o","\u{00F4}"=>"o","\u{00F6}"=>"o","\u{00F5}"=>"o","\u{00FA}"=>"u","\u{00F9}"=>"u","\u{00FB}"=>"u","\u{00FC}"=>"u","\u{00FD}"=>"y"]);
		}
		return ':' . preg_replace('/[\p{M}\p{Z}\s]+/u', '', $lower);
	}
}
