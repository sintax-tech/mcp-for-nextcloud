<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Pptx;

use DOMElement;
use DOMXPath;
use OCA\Mcp\Modules\Files\Office\OfficeLimits;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Extraction\TextNeutralizer;
use OCA\Mcp\Modules\Files\Presentation\OfficePptxMessages;

/**
 * Locates and replaces text passages inside DrawingML paragraphs (`a:p`) of a shape text body (`p:txBody`).
 *
 * A match may span multiple `a:r` runs inside the same `a:p`: the first touched run keeps its `a:rPr`
 * formatting and holds the replacement, intermediate runs are removed, and any untouched suffix of the
 * last run keeps its own run and formatting. Passages crossing `a:p` or touching `a:fld` are refused.
 */
final class PptxParagraph {
	public const MAX_FIND_BYTES = 16384;
	public const MAX_REPLACE_BYTES = 65536;
	public const MAX_OCCURRENCES = 100;
	private const DRAWING = 'http://schemas.openxmlformats.org/drawingml/2006/main';
	private const XML_NS = 'http://www.w3.org/XML/1998/namespace';
	/** Characters of surrounding paragraph text shown on each side of a match. */
	private const CONTEXT_CHARS = 60;

	/** Static helper only. */
	private function __construct() {
	}

	/**
	 * @param string $find non-empty search text
	 * @param string $replace replacement text
	 * @return string neutralized replacement text
	 * @throws ToolFailure when either string is not valid UTF-8 or $find crosses a line/paragraph break
	 */
	public static function validateText(string $find, string $replace): string {
		if ($find === '' || strlen($find) > self::MAX_FIND_BYTES || strlen($replace) > self::MAX_REPLACE_BYTES || strpbrk($replace, "\r\n\t") !== false) {
			throw new ToolFailure(OfficePptxMessages::invalidText());
		}
		if (preg_match('//u', $find) !== 1 || preg_match('//u', $replace) !== 1) {
			throw new ToolFailure(OfficePptxMessages::invalidUtf8());
		}
		if (str_contains($find, "\n") || str_contains($find, "\r")) {
			throw new ToolFailure(OfficePptxMessages::crossesParagraph());
		}
		$clean = TextNeutralizer::clean($replace);
		if (strpbrk($clean, "\n\t") !== false) {
			throw new ToolFailure(OfficePptxMessages::invalidText());
		}
		return $clean;
	}

	/**
	 * @param DOMXPath $xpath xpath registered with `a` for DrawingML
	 * @param DOMElement $body one `p:txBody`
	 * @param string $find validated search text
	 * @param string $replace neutralized replacement text
	 * @return array{matches:list<array{paragraphIndex:int,matchIndex:int,context_before:string,context_after:string}>,paragraphs:int,crossedField:bool,crossedParagraph:bool}
	 */
	public static function scanBody(DOMXPath $xpath, DOMElement $body, string $find, string $replace): array {
		$matches = [];
		$crossedField = false;
		$texts = [];
		$pIndex = 0;
		$textBytes = 0;
		foreach ($xpath->query('./a:p', $body) ?: [] as $paragraph) {
			if (!$paragraph instanceof DOMElement) {
				continue;
			}
			$segments = self::segments($paragraph);
			$full = self::concat($segments);
			if (strlen($full) > OfficeLimits::MAX_PART_BYTES - $textBytes) {
				throw new ToolFailure(OfficePptxMessages::invalidText());
			}
			$textBytes += strlen($full);
			$texts[] = $full;
			$matchIndex = 0;
			foreach (self::positions($full, $find) as $start) {
				$end = $start + strlen($find);
				$kind = self::classify($segments, $start, $end);
				if ($kind === 'field') {
					$crossedField = true;
					continue;
				}
				if ($kind !== 'run') {
					continue;
				}
				if (count($matches) >= self::MAX_OCCURRENCES) {
					throw new ToolFailure(OfficePptxMessages::tooManyOccurrences());
				}
				$matches[] = [
					'paragraphIndex' => $pIndex,
					'matchIndex' => $matchIndex,
					'context_before' => self::context($full, $start, $end, $find),
					'context_after' => self::context($full, $start, $end, $replace),
				];
				$matchIndex++;
			}
			$pIndex++;
		}
		$crossedParagraph = $matches === [] && count($texts) >= 2
			&& (str_contains(implode('', $texts), $find) || str_contains(implode(' ', $texts), $find));
		return ['matches' => $matches, 'paragraphs' => $pIndex, 'crossedField' => $crossedField, 'crossedParagraph' => $crossedParagraph];
	}

	/**
	 * Applies one previously located replacement in place on the paragraph DOM and returns its new text.
	 *
	 * @param DOMElement $paragraph the target `a:p`
	 * @param string $find validated search text
	 * @param string $replace neutralized replacement text
	 * @param int $matchIndex 0-based valid-match index within $paragraph
	 * @return string full paragraph text after the replacement
	 * @throws ToolFailure when the target match cannot be located cleanly
	 */
	public static function apply(DOMElement $paragraph, string $find, string $replace, int $matchIndex): string {
		$segments = self::segments($paragraph);
		$full = self::concat($segments);
		$valid = 0;
		foreach (self::positions($full, $find) as $start) {
			$end = $start + strlen($find);
			if (self::classify($segments, $start, $end) !== 'run') {
				continue;
			}
			if ($valid !== $matchIndex) {
				$valid++;
				continue;
			}
			$touched = [];
			foreach ($segments as $seg) {
				if ($seg['kind'] === 'run' && $seg['start'] < $end && $seg['end'] > $start && $seg['run'] !== null && $seg['t'] !== null) {
					$touched[] = $seg;
				}
			}
			self::replaceRuns($touched, $start, $end, $replace);
			return self::concat(self::segments($paragraph));
		}
		throw new ToolFailure(OfficePptxMessages::notFound());
	}

	/**
	 * @param DOMElement $paragraph one `a:p`
	 * @return string concatenated text of its inline children
	 */
	public static function paragraphText(DOMElement $paragraph): string {
		return self::concat(self::segments($paragraph));
	}

	/**
	 * @param DOMElement $paragraph one `a:p`
	 * @return list<array{kind:string,text:string,start:int,end:int,run:?DOMElement,t:?DOMElement}>
	 */
	private static function segments(DOMElement $paragraph): array {
		$segments = [];
		$offset = 0;
		for ($child = $paragraph->firstChild; $child !== null; $child = $child->nextSibling) {
			if (!$child instanceof DOMElement || $child->namespaceURI !== self::DRAWING) {
				continue;
			}
			if ($child->localName === 'r') {
				for ($node = $child->firstChild; $node !== null; $node = $node->nextSibling) {
					if ($node instanceof DOMElement && $node->namespaceURI === self::DRAWING && $node->localName === 't') {
						$text = $node->textContent;
						$segments[] = ['kind' => 'run', 'text' => $text, 'start' => $offset, 'end' => $offset + strlen($text), 'run' => $child, 't' => $node];
						$offset += strlen($text);
					}
				}
			} elseif ($child->localName === 'fld') {
				$text = '';
				foreach ($child->getElementsByTagNameNS(self::DRAWING, 't') as $t) {
					$text .= $t->textContent;
				}
				$segments[] = ['kind' => 'field', 'text' => $text, 'start' => $offset, 'end' => $offset + strlen($text), 'run' => null, 't' => null];
				$offset += strlen($text);
			} elseif ($child->localName === 'br' || $child->localName === 'tab') {
				$ch = $child->localName === 'br' ? "\n" : "\t";
				$segments[] = ['kind' => $child->localName, 'text' => $ch, 'start' => $offset, 'end' => $offset + 1, 'run' => null, 't' => null];
				$offset += 1;
			}
		}
		return $segments;
	}

	/**
	 * @param list<array{kind:string,text:string,start:int,end:int,run:?DOMElement,t:?DOMElement}> $segments
	 * @return string concatenated text
	 */
	private static function concat(array $segments): string {
		$out = '';
		foreach ($segments as $seg) {
			if (strlen($seg['text']) > OfficeLimits::MAX_PART_BYTES - strlen($out)) {
				throw new ToolFailure(OfficePptxMessages::invalidText());
			}
			$out .= $seg['text'];
		}
		return $out;
	}

	/**
	 * @param string $haystack paragraph text
	 * @param string $needle search text
	 * @return \Generator<int> non-overlapping byte offsets
	 */
	private static function positions(string $haystack, string $needle): \Generator {
		$len = strlen($needle);
		for ($offset = 0; $len > 0 && ($pos = strpos($haystack, $needle, $offset)) !== false; $offset = $pos + $len) {
			yield $pos;
		}
	}

	/**
	 * @param list<array{kind:string,text:string,start:int,end:int,run:?DOMElement,t:?DOMElement}> $segments
	 * @param int $start inclusive byte offset
	 * @param int $end exclusive byte offset
	 * @return string 'run' when editable, 'field' when touching/crossing a:fld, or 'other'
	 */
	private static function classify(array $segments, int $start, int $end): string {
		$sawRun = false;
		foreach ($segments as $seg) {
			$overlaps = $seg['start'] < $end && $seg['end'] > $start;
			$barrierInside = $seg['start'] === $seg['end'] && $seg['start'] > $start && $seg['start'] < $end;
			if (!$overlaps && !$barrierInside) {
				continue;
			}
			if ($seg['kind'] === 'field') {
				return 'field';
			}
			if ($seg['kind'] !== 'run') {
				return 'other';
			}
			$sawRun = true;
		}
		return $sawRun ? 'run' : 'other';
	}

	/**
	 * @param list<array{kind:string,text:string,start:int,end:int,run:DOMElement,t:DOMElement}> $touched
	 * @param int $start inclusive match byte offset
	 * @param int $end exclusive match byte offset
	 * @param string $replace neutralized replacement text
	 * @return void
	 */
	private static function replaceRuns(array $touched, int $start, int $end, string $replace): void {
		$first = $touched[0];
		$last = $touched[count($touched) - 1];
		$prefix = substr($first['text'], 0, $start - $first['start']);
		$suffix = substr($last['text'], $end - $last['start']);
		if (count($touched) === 1) {
			self::writeText($first['t'], $prefix . $replace . $suffix);
			return;
		}
		self::writeText($first['t'], $prefix . $replace);
		for ($i = 1; $i < count($touched) - 1; $i++) {
			$touched[$i]['run']->parentNode?->removeChild($touched[$i]['run']);
		}
		if ($suffix === '') {
			$last['run']->parentNode?->removeChild($last['run']);
		} else {
			self::writeText($last['t'], $suffix);
		}
	}

	/**
	 * @param DOMElement $node target `a:t` element
	 * @param string $text replacement text
	 * @return void
	 */
	private static function writeText(DOMElement $node, string $text): void {
		$node->textContent = $text;
		if ($text !== '' && preg_match('/^\s|\s$|\s{2,}/u', $text) === 1) {
			$node->setAttributeNS(self::XML_NS, 'xml:space', 'preserve');
		}
	}

	/**
	 * @param string $full original paragraph text
	 * @param int $start match start byte offset
	 * @param int $end match end byte offset
	 * @param string $middle matched or replacement text
	 * @return string bounded neutralized context string
	 */
	private static function context(string $full, int $start, int $end, string $middle): string {
		$before = TextNeutralizer::clean(substr($full, 0, $start));
		$after = TextNeutralizer::clean(substr($full, $end));
		$lead = mb_strlen($before) > self::CONTEXT_CHARS ? '…' . mb_substr($before, -self::CONTEXT_CHARS) : $before;
		$tail = mb_strlen($after) > self::CONTEXT_CHARS ? mb_substr($after, 0, self::CONTEXT_CHARS) . '…' : $after;
		return $lead . TextNeutralizer::clean($middle) . $tail;
	}
}
