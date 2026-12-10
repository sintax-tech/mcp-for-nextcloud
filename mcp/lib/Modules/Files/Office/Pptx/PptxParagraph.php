<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Pptx;

use DOMElement;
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
		if (preg_match('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', $find . $replace) !== 0) {
			throw new ToolFailure(OfficePptxMessages::invalidXmlText());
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
	 * @param list<list<array{kind:string,text:string,start:int,end:int,run:?DOMElement,t:?DOMElement}>> $paragraphs streamed inline segments
	 * @param string $find validated search
	 * @param string $replace neutralized replacement
	 * @return array<string,mixed> bounded occurrences and boundary refusals
	 */
	public static function scanParagraphs(array $paragraphs, string $find, string $replace): array {
		$matches = [];
		$crossedField = false;
		$crossedInline = false;
		$texts = [];
		$pIndex = 0;
		$textBytes = 0;
		foreach ($paragraphs as $segments) {
			$full = self::concat($segments);
			if (strlen($full) > OfficeLimits::MAX_PART_BYTES - $textBytes) {
				throw new ToolFailure(OfficePptxMessages::editTooLarge());
			}
			$textBytes += strlen($full);
			$texts[] = $full;
			$paragraphHash = null;
			foreach (self::positions($full, $find) as $start) {
				$end = $start + strlen($find);
				$kind = self::classify($segments, $start, $end);
				if ($kind === 'field') {
					$crossedField = true;
					continue;
				}
				if ($kind !== 'run') {
					$crossedInline = true;
					continue;
				}
				if (count($matches) >= self::MAX_OCCURRENCES) {
					throw new ToolFailure(OfficePptxMessages::tooManyOccurrences());
				}
				$matches[] = [
					'paragraphIndex' => $pIndex,
					'matchStart' => $start,
					'paragraphHash' => $paragraphHash ??= hash('sha256', $full),
					'context_before' => self::context($full, $start, $end, $find),
					'context_after' => self::context($full, $start, $end, $replace),
				];
			}
			$pIndex++;
		}
		$crossedParagraph = $matches === [] && count($texts) >= 2
			&& (str_contains(implode('', $texts), $find) || str_contains(implode(' ', $texts), $find));
		return ['matches' => $matches, 'paragraphs' => $pIndex, 'crossedInline' => $crossedInline, 'crossedField' => $crossedField, 'crossedParagraph' => $crossedParagraph];
	}

	/**
	 * Applies one previously located replacement in place on the paragraph DOM and returns its new text.
	 *
	 * @param DOMElement $paragraph the target `a:p`
	 * @param string $find validated search text
	 * @param string $replace neutralized replacement text
	 * @param int $start exact byte offset found by the scanner
	 * @param string $paragraphHash digest of the original text seen by the scanner
	 * @return string expected paragraph text for independent verification after serialization
	 * @throws ToolFailure when the DOM disagrees with the scan
	 */
	public static function apply(DOMElement $paragraph, string $find, string $replace, int $start, string $paragraphHash): string {
		$full = self::concat(self::segments($paragraph));
		$end = $start + strlen($find);
		if (hash('sha256', $full) !== $paragraphHash || substr($full, $start, strlen($find)) !== $find
			|| self::classify(self::segments($paragraph), $start, $end) !== 'run') {
			throw new ToolFailure(OfficePptxMessages::verificationFailed());
		}

		$touched = [];
		foreach (self::segments($paragraph) as $segment) {
			if ($segment['kind'] === 'run' && $segment['start'] < $end && $segment['end'] > $start) {
				$touched[] = $segment;
			}
		}
		self::replaceRuns($touched, $start, $end, $replace);
		return substr_replace($full, $replace, $start, strlen($find));
	}

	/** @param DOMElement $paragraph saved drawing paragraph @param string $expected text expected after editing @return bool byte-for-byte agreement */
	public static function matchesText(DOMElement $paragraph, string $expected): bool {
		$offset = 0;
		$expectedBytes = strlen($expected);
		foreach (self::segments($paragraph) as $segment) {
			$text = $segment['text'];
			$length = strlen($text);
			if ($length > $expectedBytes - $offset || ($length > 0 && substr_compare($expected, $text, $offset, $length) !== 0)) {
				return false;
			}
			$offset += $length;
		}
		return $offset === $expectedBytes;
	}

	/**
	 * @param DOMElement $paragraph one `a:p`
	 * @return \Generator<int,array{kind:string,text:string,start:int,end:int,run:?DOMElement,t:?DOMElement}>
	 */
	private static function segments(DOMElement $paragraph): \Generator {
		$offset = 0;
		for ($child = $paragraph->firstChild; $child !== null; $child = $child->nextSibling) {
			if (!$child instanceof DOMElement || $child->namespaceURI !== self::DRAWING) {
				continue;
			}
			if ($child->localName === 'r') {
				for ($node = $child->firstChild; $node !== null; $node = $node->nextSibling) {
					if ($node instanceof DOMElement && $node->namespaceURI === self::DRAWING && $node->localName === 't') {
						$text = $node->textContent;
						yield ['kind' => 'run', 'text' => $text, 'start' => $offset, 'end' => $offset + strlen($text), 'run' => $child, 't' => $node];
						$offset += strlen($text);
					}
				}
			} elseif ($child->localName === 'fld') {
				$text = '';
				foreach ($child->getElementsByTagNameNS(self::DRAWING, 't') as $t) {
					$text .= $t->textContent;
				}
				yield ['kind' => 'field', 'text' => $text, 'start' => $offset, 'end' => $offset + strlen($text), 'run' => null, 't' => null];
				$offset += strlen($text);
			} elseif ($child->localName === 'br' || $child->localName === 'tab') {
				$ch = $child->localName === 'br' ? "\n" : "\t";
				yield ['kind' => $child->localName, 'text' => $ch, 'start' => $offset, 'end' => $offset + 1, 'run' => null, 't' => null];
				$offset += 1;
			}
		}
	}

	/**
	 * @param iterable<array{kind:string,text:string,start:int,end:int,run:?DOMElement,t:?DOMElement}> $segments
	 * @return string concatenated text
	 */
	private static function concat(iterable $segments): string {
		$out = '';
		foreach ($segments as $seg) {
			if (strlen($seg['text']) > OfficeLimits::MAX_PART_BYTES - strlen($out)) {
				throw new ToolFailure(OfficePptxMessages::editTooLarge());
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
	 * @param iterable<array{kind:string,text:string,start:int,end:int,run:?DOMElement,t:?DOMElement}> $segments
	 * @param int $start inclusive byte offset
	 * @param int $end exclusive byte offset
	 * @return string 'run' when editable, 'field' when touching/crossing a:fld, or 'other'
	 */
	private static function classify(iterable $segments, int $start, int $end): string {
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
	}

	/**
	 * @param string $full original paragraph text
	 * @param int $start match start byte offset
	 * @param int $end match end byte offset
	 * @param string $middle matched or replacement text
	 * @return string bounded neutralized context string
	 */
	private static function context(string $full, int $start, int $end, string $middle): string {
		$before = TextNeutralizer::clean(mb_strcut($full, max(0, $start - 256), min(256, $start), 'UTF-8'));
		$after = TextNeutralizer::clean(mb_strcut($full, $end, 256, 'UTF-8'));
		$lead = mb_strlen($before) > self::CONTEXT_CHARS ? '…' . mb_substr($before, -self::CONTEXT_CHARS) : $before;
		$tail = mb_strlen($after) > self::CONTEXT_CHARS ? mb_substr($after, 0, self::CONTEXT_CHARS) . '…' : $after;
		return $lead . TextNeutralizer::clean($middle) . $tail;
	}
}
