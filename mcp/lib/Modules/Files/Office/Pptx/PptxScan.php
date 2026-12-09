<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files\Office\Pptx;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Office\OfficeXml;
use OCA\Mcp\Modules\Files\Presentation\OfficePptxMessages;
use XMLReader;

/** Streams slide shapes into bounded inline segments, with no DOM allocation during occurrence discovery. */
final class PptxScan {
	private const P = 'http://schemas.openxmlformats.org/presentationml/2006/main';
	private const A = 'http://schemas.openxmlformats.org/drawingml/2006/main';
	private const MC = 'http://schemas.openxmlformats.org/markup-compatibility/2006';
	private const CHROME = ['sldNum', 'dt', 'ftr', 'hdr', 'sldImg'];

	/** Paths of singleton elements within a shape. The DOM otherwise uses the first while streaming sees each. */
	private const SINGLETONS = ['p:nvSpPr', 'p:nvSpPr/p:cNvPr', 'p:nvSpPr/p:nvPr/p:ph', 'p:txBody'];

	/** Static scanner only. */
	private function __construct() {}

	/**
	 * @param string $xml preflighted slide or notes XML
	 * @param bool $notes whether to skip notes chrome
	 * @param string $find search text
	 * @param string $replace replacement text
	 * @param int $slide presentation-order number for diagnostics
	 * @param bool $filtered whether the caller selected this slide
	 * @return array<string,mixed> matches and boundary flags
	 */
	public static function part(string $xml, bool $notes, string $find, string $replace, int $slide, bool $filtered): array {
		return OfficeXml::stream($xml, static function (XMLReader $r) use ($notes, $find, $replace, $slide, $filtered): array {
			$out = ['matches' => [], 'paragraphs' => 0, 'crossedField' => false, 'crossedParagraph' => false, 'crossedInline' => false, 'table' => false];
			$stack = [];
			$shape = null;
			$index = 0;
			$segmentCount = 0;
			$table = null;
			$tableText = '';
			while ($r->read()) {
				if ($r->nodeType === XMLReader::ELEMENT) {
					if ($r->depth === 0 && !PptxSlides::isPartRoot($r->namespaceURI, $r->localName, $notes)) {
						throw new ToolFailure(OfficePptxMessages::unexpectedStructure());
					}
					$prefix = match ($r->namespaceURI) {
						self::P => 'p:',
						self::A => 'a:',
						self::MC => 'mc:',
						default => '?',
					};
					$name = $prefix . $r->localName;
					if (($stack[$r->depth - 1] ?? null) === 'a:t' || ($name === 'p:sp' && $shape !== null)) {
						throw new ToolFailure(OfficePptxMessages::unexpectedStructure());
					}
					$stack[$r->depth] = $name;
					if ($name === 'a:tbl') { $table = $r->depth; $tableText = ''; }
					if ($name === 'p:sp') {
						$shape = ['depth' => $r->depth, 'name' => '', 'id' => '', 'skip' => false, 'body' => false, 'paragraphs' => [],
							'seen' => [], 'variant' => self::variant($stack)];
					}
					if ($shape !== null) {
						$relative = implode('/', array_slice($stack, $shape['depth'] + 1, $r->depth - $shape['depth']));
						if (in_array($relative, self::SINGLETONS, true)) {
							if (isset($shape['seen'][$relative])) {
								throw new ToolFailure(OfficePptxMessages::unexpectedStructure());
							}
							$shape['seen'][$relative] = true;
						}
						if ($relative === 'p:nvSpPr/p:cNvPr') {
							$shape['name'] = $r->getAttribute('name') ?? '';
							$shape['id'] = $r->getAttribute('id') ?? '';
						}
						if ($relative === 'p:nvSpPr/p:nvPr/p:ph') { $shape['skip'] = $notes && in_array($r->getAttribute('type'), self::CHROME, true); }
						if ($relative === 'p:txBody') { $shape['body'] = true; }
						if ($relative === 'p:txBody/a:p') { $shape['paragraphs'][] = []; $out['paragraphs']++; }
						if (in_array($relative, ['p:txBody/a:p/a:fld', 'p:txBody/a:p/a:br', 'p:txBody/a:p/a:tab', 'p:txBody/a:p/a:r/a:t'], true)) {
							if (++$segmentCount > PptxEditLimits::MAX_SEGMENTS) {
								throw new ToolFailure(OfficePptxMessages::scanSegmentsTooMany($slide, $notes, $filtered));
							}
							// A self-closing text run has no text and is not an inline barrier.
							if ($name === 'a:t' && $r->isEmptyElement) {
								unset($stack[$r->depth]);
								continue;
							}
							$p = count($shape['paragraphs']) - 1;
							$segments = &$shape['paragraphs'][$p];
							$last = $segments === [] ? 0 : $segments[array_key_last($segments)]['end'];
							$kind = match ($name) { 'a:fld' => 'field', 'a:br' => 'br', 'a:tab' => 'tab', default => 'run' };
							$text = match ($kind) { 'br' => "\n", 'tab' => "\t", default => '' };
							$segments[] = ['kind' => $kind, 'text' => $text, 'start' => $last, 'end' => $last + strlen($text), 'run' => null, 't' => null];
							unset($segments);
						}
					}
					if ($r->isEmptyElement) {
						if ($name === 'p:sp') { $shape = null; }
						if ($name === 'a:tbl') { $table = null; }
						unset($stack[$r->depth]);
					}
				} elseif (in_array($r->nodeType, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::WHITESPACE, XMLReader::SIGNIFICANT_WHITESPACE], true)) {
					if (($stack[$r->depth - 1] ?? '') !== 'a:t') { continue; }
					if ($table !== null) { $tableText .= $r->value; }
					if ($shape !== null) {
						$relative = implode('/', array_slice($stack, $shape['depth'] + 1, $r->depth - $shape['depth'] - 1));
						if (!in_array($relative, ['p:txBody/a:p/a:r/a:t', 'p:txBody/a:p/a:fld/a:t'], true)) { continue; }
						$p = count($shape['paragraphs']) - 1;
						$i = array_key_last($shape['paragraphs'][$p]);
						$shape['paragraphs'][$p][$i]['text'] .= $r->value;
						$shape['paragraphs'][$p][$i]['end'] += strlen($r->value);
					}
				} elseif ($r->nodeType === XMLReader::END_ELEMENT) {
					if ($table === $r->depth) { $out['table'] = $out['table'] || str_contains($tableText, $find); $table = null; $tableText = ''; }
					if ($shape !== null && $shape['depth'] === $r->depth) {
						if ($shape['body'] && !$shape['skip']) {
							$scan = PptxParagraph::scanParagraphs($shape['paragraphs'], $find, $replace);
							foreach (['crossedField', 'crossedParagraph', 'crossedInline'] as $flag) { $out[$flag] = $out[$flag] || $scan[$flag]; }
							$label = PptxSlides::shapeName($shape['name'], $index + 1);
							$identity = PptxSlides::shapeIdentity($shape['id'], $shape['name']);
							foreach ($scan['matches'] as $hit) {
								if (count($out['matches']) >= PptxParagraph::MAX_OCCURRENCES) { throw new ToolFailure(OfficePptxMessages::tooManyOccurrences()); }
								$out['matches'][] = $hit + ['shapeIndex' => $index, 'shape' => $label, 'shapeIdentity' => $identity, 'variant' => $shape['variant']];
							}
							$index++;
						}
						$shape = null;
					}
					unset($stack[$r->depth]);
				}
			}
			return $out;
		});
	}
	/** @param list<string> $stack open elements @return 'choice'|'fallback'|'alternate'|null innermost compatibility branch */
	private static function variant(array $stack): ?string {
		for ($i = count($stack) - 2; $i >= 0; $i--) {
			if ($stack[$i] === 'mc:AlternateContent') {
				return match ($stack[$i + 1]) {
					'mc:Choice' => 'choice',
					'mc:Fallback' => 'fallback',
					default => 'alternate',
				};
			}
		}
		return null;
	}

}
