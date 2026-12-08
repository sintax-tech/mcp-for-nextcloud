<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office;

use OCA\Mcp\Modules\Files\Extraction\OdsText;
use OCA\Mcp\Modules\Files\Extraction\TextNeutralizer;
use XMLReader;

/**
 * The text of a PPTX presentation: `## Slide N` per slide in presentation order, one line per paragraph of its shapes
 * and tables in document order, then `Notes:` and the paragraphs of the speaker notes, when there are any. A line break
 * inside a paragraph becomes " / ", and the text is neutralized ({@see TextNeutralizer}). Slide numbers, dates, footers and
 * headers of the notes page are left out.
 *
 * Every part is streamed with XMLReader, never loaded as a DOM, so libxml holds one node at a time whatever the size of
 * a slide. Every fragment, slide header and paragraph counts against {@see OdsText::MAX_CELLS} and {@see OdsText::MAX_BYTES}
 * before it is kept; past either nothing more is kept, the parts are still read, and the whole text is refused as too
 * large, never cut.
 */
final class PptxText {
	/** Placeholders of a notes page that are not the notes. */
	private const NOT_NOTES = ['sldNum', 'dt', 'ftr', 'hdr', 'sldImg'];

	/** Paragraphs written so far. */
	private int $paragraphs = 0;

	/** Bytes of text written so far. */
	private int $bytes = 0;

	/** Whether a ceiling was passed: nothing more is kept, the slides are still read, then all is refused. */
	private bool $over = false;

	/**
	 * @param OfficePackage $package the open presentation
	 * @return string the slides as text
	 * @throws OfficeRefusal when a part is missing or unsafe ({@see OfficeRefusal::TOO_LARGE} past a ceiling)
	 */
	public static function extract(OfficePackage $package): string {
		$extractor = new self();
		$text = $extractor->presentation($package);
		if ($extractor->over) {
			throw new OfficeRefusal(OfficeRefusal::TOO_LARGE, 'text');
		}
		return $text;
	}

	/**
	 * @param OfficePackage $package the open presentation
	 * @return string every slide, separated by a blank line
	 */
	private function presentation(OfficePackage $package): string {
		$main = OfficePartKind::firstTarget($package->relationships(''), '/officeDocument')
			?? throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'presentation');
		$byId = array_column($package->relationships($main), null, 'id');
		$sections = [];
		$number = 0;
		foreach (self::slideIds($package->part($main)) as $id) {
			// The relationship, the content type and the root must all be a slide's: a slide master is not a slide.
			$part = OfficePartKind::target($package, $byId[$id] ?? null, OfficePartKind::SLIDE, 'slide');
			$number++;
			$this->count(0, strlen('## Slide ' . $number) + 2);
			$lines = ['## Slide ' . $number, ...$this->paragraphs($package->part($part), OfficePartKind::SLIDE)];
			foreach ($package->relationships($part) as $rel) {
				if (OfficePartKind::of($rel, [OfficePartKind::NOTES]) !== null) {
					$notes = $this->paragraphs($package->part(OfficePartKind::target($package, $rel, OfficePartKind::NOTES, 'notes')), OfficePartKind::NOTES);
					if ($notes !== [] && !$this->count(0, strlen('Notes:') + 1)) {
						array_push($lines, 'Notes:', ...$notes);
					}
				}
			}
			if (!$this->over) {
				$sections[] = implode("\n", $lines);
			}
		}
		return implode("\n\n", $sections);
	}

	/**
	 * @param string $xml the presentation part
	 * @return list<string> relationship id of each slide, in presentation order
	 */
	private static function slideIds(string $xml): array {
		return OfficeXml::stream($xml, static function (XMLReader $reader): array {
			$ids = [];
			while ($reader->read()) {
				if ($reader->nodeType === XMLReader::ELEMENT && $reader->depth === 0) {
					OoxmlNamespaces::assertRoot($reader, OoxmlNamespaces::PRESENTATION);
				}
				if ($reader->nodeType === XMLReader::ELEMENT && OoxmlNamespaces::is((string)$reader->namespaceURI, OoxmlNamespaces::PRESENTATION) && $reader->localName === 'sldId') {
					if (count($ids) >= OfficeLimits::MAX_ENTRIES) { // every slide is a part: more cannot be real
						throw new OfficeRefusal(OfficeRefusal::TOO_LARGE, 'slides');
					}
					$ids[] = OoxmlNamespaces::relationshipId($reader);
				}
			}
			return $ids;
		});
	}

	/**
	 * @param string $xml a slide or a notes page
	 * @param string $kind {@see OfficePartKind::SLIDE}, or {@see OfficePartKind::NOTES} to leave out the placeholders of a
	 *                     notes page that are not the notes; the root must be that kind's
	 * @return list<string> its non-empty paragraphs, in document order
	 */
	private function paragraphs(string $xml, string $kind): array {
		$notes = $kind === OfficePartKind::NOTES;
		return OfficeXml::stream($xml, function (XMLReader $reader) use ($notes, $kind): array {
			$lines = [];
			$shapes = []; // placeholder type of each open p:sp, innermost last
			$text = null;
			$inText = false;
			while ($reader->read()) {
				if ($reader->nodeType === XMLReader::ELEMENT && $reader->depth === 0) {
					OfficePartKind::assertRoot($reader, $kind, $notes ? 'notes' : 'slide');
				}
				$element = $reader->nodeType === XMLReader::ELEMENT;
				if (($element || $reader->nodeType === XMLReader::END_ELEMENT) && OoxmlNamespaces::is((string)$reader->namespaceURI, OoxmlNamespaces::PRESENTATION)) {
					if ($reader->localName === 'sp' && $element && !$reader->isEmptyElement) {
						$shapes[] = '';
					} elseif ($reader->localName === 'sp' && !$element) {
						array_pop($shapes);
					} elseif ($reader->localName === 'ph' && $element && $shapes !== []) {
						$shapes[array_key_last($shapes)] = (string)$reader->getAttribute('type');
					}
				} elseif (OoxmlNamespaces::is((string)$reader->namespaceURI, OoxmlNamespaces::DRAWING) && ($element || $reader->nodeType === XMLReader::END_ELEMENT)) {
					if ($reader->localName === 'p') {
						if ($element && !$reader->isEmptyElement) {
							$skip = $notes && in_array(end($shapes), self::NOT_NOTES, true);
							$text = $skip ? null : '';
						} elseif (!$element && $text !== null) {
							$this->line($lines, $text);
							$text = null;
						}
					} elseif ($reader->localName === 't') {
						$inText = $element && !$reader->isEmptyElement;
					} elseif ($reader->localName === 'br' && $element && $text !== null && !$this->count(0, 3)) {
						$text .= ' / ';
					}
				} elseif ($inText && $text !== null && in_array($reader->nodeType, [XMLReader::TEXT, XMLReader::SIGNIFICANT_WHITESPACE, XMLReader::CDATA], true)) {
					// Each fragment is counted before it is appended.
					if (!$this->count(0, strlen($reader->value))) {
						$text .= $reader->value;
					}
				}
			}
			return $lines;
		});
	}

	/**
	 * @param list<string> $lines the paragraphs so far, the new one appended when it has text and fits
	 * @param string $text the raw text of one paragraph
	 */
	private function line(array &$lines, string $text): void {
		$text = trim(TextNeutralizer::clean((string)preg_replace(['/\r\n|\r|\n|\x0C/', '/\t/'], [' / ', ' '], $text)));
		if ($text !== '' && !$this->count(1, 1)) {
			$lines[] = $text;
		}
	}

	/**
	 * @param int $paragraphs paragraphs about to be written
	 * @param int $bytes bytes about to be written
	 * @return bool whether a ceiling is passed (now or before), in which case nothing more is written
	 */
	private function count(int $paragraphs, int $bytes): bool {
		$this->paragraphs += $paragraphs;
		$this->bytes += $bytes;
		if ($this->paragraphs > OdsText::MAX_CELLS || $this->bytes > OdsText::MAX_BYTES) {
			$this->over = true;
		}
		return $this->over;
	}
}
