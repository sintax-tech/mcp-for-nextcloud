<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Pptx;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Extraction\OdsText;
use OCA\Mcp\Modules\Files\Extraction\TextExtractor;
use OCA\Mcp\Modules\Files\Office\OfficeLimits;
use OCA\Mcp\Modules\Files\Office\OfficePackage;
use OCA\Mcp\Modules\Files\Office\OfficePackages;
use OCA\Mcp\Modules\Files\Office\OfficeRefusal;
use OCA\Mcp\Modules\Files\Office\OfficeXml;
use OCA\Mcp\Modules\Files\Presentation\OfficePptxMessages;

/**
 * Opens a PPTX presentation via {@see OfficePackages}, locates text occurrences inside slide shapes
 * (`p:sp`/`p:txBody`) and optional speaker notes in presentation order, rewrites only the single changed
 * XML part while preserving every other entry byte for byte, and verifies read-back paragraphs.
 */
final class PptxDocument {
	/** @param OfficePackages $packages OOXML package opener and byte-preserving rewriter */
	public function __construct(private OfficePackages $packages) {
	}

	/**
	 * @param string $path normalized file path
	 * @return bool whether the file extension identifies an OOXML PowerPoint presentation
	 */
	public static function isSupportedName(string $path): bool {
		return PptxSlides::isSupportedName($path);
	}

	/**
	 * Scans the presentation and either returns an ambiguity list or builds the rewritten PPTX bytes for one match.
	 *
	 * @param string $bytes raw PPTX file bytes
	 * @param string $find exact search passage
	 * @param string $replace replacement text
	 * @param int|null $slide optional 1-based slide number in presentation order
	 * @param int|null $occurrence optional 1-based occurrence index
	 * @param bool $notes whether to include speaker notes
	 * @param int $maxFileBytes effective file-read ceiling for the rewritten archive
	 * @return array<string, mixed> either ambiguous match list or selected replacement with rewritten bytes
	 * @throws ToolFailure when the package, text, slide, occurrence or limits refuse the edit
	 */
	public function prepare(
		string $bytes,
		string $find,
		string $replace,
		?int $slide,
		?int $occurrence,
		bool $notes,
		int $maxFileBytes,
	): array {
		$cleanReplace = PptxParagraph::validateText($find, $replace);
		$package = $this->open($bytes);
		try {
			if ($package->signed()) {
				throw new ToolFailure(OfficePptxMessages::signed());
			}
			$macros = $package->macros();
			$slides = PptxSlides::resolve($package);
			if ($slide !== null && ($slide < 1 || $slide > count($slides))) {
				throw new ToolFailure(OfficePptxMessages::slideOutOfRange($slide, count($slides)));
			}
			$scan = $this->scan($package, $slides, $slide, $notes, $find, $cleanReplace);
			$matches = $scan['matches'];
			if ($matches === []) {
				if ($scan['crossedField']) {
					throw new ToolFailure(OfficePptxMessages::crossesField());
				}
				if ($scan['crossedParagraph']) {
					throw new ToolFailure(OfficePptxMessages::crossesParagraph());
				}
				throw new ToolFailure(OfficePptxMessages::notFound());
			}
			if ($occurrence === null && count($matches) > 1) {
				return ['ambiguous' => true, 'matches' => $matches, 'macros' => $macros, 'slideCount' => count($slides)];
			}
			$chosenIndex = $occurrence ?? 1;
			if ($chosenIndex < 1 || $chosenIndex > count($matches)) {
				throw new ToolFailure(OfficePptxMessages::occurrenceOutOfRange($chosenIndex, count($matches)));
			}
			$selected = $matches[$chosenIndex - 1];
			[$rewritten, $expectedParagraph] = $this->rewrite($package, $selected, $find, $cleanReplace, $maxFileBytes);
			return [
				'ambiguous' => false,
				'selected' => $selected,
				'total' => count($matches),
				'macros' => $macros,
				'slideCount' => count($slides),
				'bytes' => $rewritten,
				'expectedParagraph' => $expectedParagraph,
			];
		} catch (OfficeRefusal $e) {
			throw new ToolFailure(OfficePptxMessages::refusal($e->reason));
		} finally {
			$package->close();
		}
	}

	/**
	 * Re-opens the saved presentation bytes and verifies the targeted shape paragraph holds the expected text.
	 *
	 * @param string $bytes bytes read back from Nextcloud after writing
	 * @param string $part archive path of the modified slide or notes part
	 * @param bool $isNotes whether $part is a notesSlide
	 * @param int $shapeIndex 0-based editable shape index in $part
	 * @param int $paragraphIndex 0-based paragraph index in that shape's `p:txBody`
	 * @param string $expectedParagraph exact expected paragraph text after replacement
	 * @return bool whether the package opens cleanly and the paragraph text matches
	 */
	public function verifyParagraph(
		string $bytes,
		string $part,
		bool $isNotes,
		int $shapeIndex,
		int $paragraphIndex,
		string $expectedParagraph,
	): bool {
		$package = $this->packages->open($bytes);
		try {
			if (!$package->has($part)) {
				return false;
			}
			$xpath = PptxSlides::xpath(OfficeXml::dom($package->part($part)));
			$shapes = PptxSlides::shapes($xpath, $isNotes);
			$paragraph = isset($shapes[$shapeIndex]) ? PptxSlides::paragraphAt($xpath, $shapes[$shapeIndex], $paragraphIndex) : null;
			return $paragraph !== null && PptxParagraph::paragraphText($paragraph) === $expectedParagraph;
		} finally {
			$package->close();
		}
	}

	/**
	 * @param string $bytes raw archive bytes
	 * @return OfficePackage open verified package
	 * @throws ToolFailure when the archive fails {@see OfficePackages::open()}
	 */
	private function open(string $bytes): OfficePackage {
		try {
			return $this->packages->open($bytes);
		} catch (OfficeRefusal $e) {
			throw new ToolFailure(OfficePptxMessages::refusal($e->reason));
		}
	}

	/**
	 * @param OfficePackage $package open package
	 * @param list<array{number:int,part:string,notes:?string}> $slides slides in presentation order
	 * @param int|null $slideFilter optional 1-based slide filter
	 * @param bool $includeNotes whether to scan speaker notes
	 * @param string $find validated search text
	 * @param string $replace neutralized replacement text
	 * @return array{matches:list<array<string,mixed>>,crossedField:bool,crossedParagraph:bool}
	 */
	private function scan(
		OfficePackage $package,
		array $slides,
		?int $slideFilter,
		bool $includeNotes,
		string $find,
		string $replace,
	): array {
		$matches = [];
		$crossedField = false;
		$crossedParagraph = false;
		$paragraphs = 0;
		foreach ($slides as $slide) {
			if ($slideFilter !== null && $slide['number'] !== $slideFilter) {
				continue;
			}
			$targets = [['part' => $slide['part'], 'location' => 'slide', 'isNotes' => false]];
			if ($includeNotes && $slide['notes'] !== null) {
				$targets[] = ['part' => $slide['notes'], 'location' => 'notes', 'isNotes' => true];
			}
			foreach ($targets as $target) {
				$xpath = PptxSlides::xpath(OfficeXml::dom($package->part($target['part'])));
				foreach (PptxSlides::shapes($xpath, $target['isNotes']) as $shapeIndex => $shape) {
					$body = PptxSlides::txBody($xpath, $shape);
					if ($body === null) {
						continue;
					}
					$scanned = PptxParagraph::scanBody($xpath, $body, $find, $replace);
					$paragraphs += $scanned['paragraphs'];
					if ($paragraphs > OdsText::MAX_CELLS) {
						throw new OfficeRefusal(OfficeRefusal::TOO_LARGE, 'paragraphs');
					}
					$crossedField = $crossedField || $scanned['crossedField'];
					$crossedParagraph = $crossedParagraph || $scanned['crossedParagraph'];
					$shapeName = PptxSlides::shapeName($xpath, $shape, $shapeIndex + 1);
					foreach ($scanned['matches'] as $hit) {
						if (count($matches) >= PptxParagraph::MAX_OCCURRENCES) {
							throw new ToolFailure(OfficePptxMessages::tooManyOccurrences());
						}
						$matches[] = [
							'occurrence' => count($matches) + 1,
							'slide' => $slide['number'],
							'location' => $target['location'],
							'part' => $target['part'],
							'shape' => $shapeName,
							'shapeIndex' => $shapeIndex,
							'paragraphIndex' => $hit['paragraphIndex'],
							'matchIndex' => $hit['matchIndex'],
							'before' => $find,
							'after' => $replace,
							'context_before' => $hit['context_before'],
							'context_after' => $hit['context_after'],
						];
					}
				}
			}
		}
		return ['matches' => $matches, 'crossedField' => $crossedField, 'crossedParagraph' => $crossedParagraph];
	}

	/**
	 * Rewrites only the single targeted XML part and reassembles the package byte-preservingly.
	 *
	 * @param OfficePackage $package open original package
	 * @param array<string, mixed> $selected chosen match metadata
	 * @param string $find validated search text
	 * @param string $replace neutralized replacement text
	 * @param int $maxFileBytes effective file size ceiling
	 * @return array{0:string,1:string} rewritten PPTX archive bytes and resulting paragraph text
	 */
	private function rewrite(
		OfficePackage $package,
		array $selected,
		string $find,
		string $replace,
		int $maxFileBytes,
	): array {
		$part = (string)$selected['part'];
		$dom = OfficeXml::dom($package->part($part));
		$xpath = PptxSlides::xpath($dom);
		$shapes = PptxSlides::shapes($xpath, $selected['location'] === 'notes');
		$shape = $shapes[(int)$selected['shapeIndex']] ?? null;
		$paragraph = $shape === null ? null : PptxSlides::paragraphAt($xpath, $shape, (int)$selected['paragraphIndex']);
		if ($paragraph === null) {
			throw new ToolFailure(OfficePptxMessages::notFound());
		}
		$expectedParagraph = PptxParagraph::apply($paragraph, $find, $replace, (int)$selected['matchIndex']);
		$newXml = $dom->saveXML();
		if (!is_string($newXml)) {
			throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'serialize');
		}
		if (strlen($newXml) > OfficeLimits::MAX_PART_BYTES) {
			throw new OfficeRefusal(OfficeRefusal::TOO_LARGE, 'part');
		}
		$bytes = $this->packages->rewrite($package, [$part => $newXml]);
		if (strlen($bytes) > $maxFileBytes) {
			throw new ToolFailure(TextExtractor::tooLarge($maxFileBytes));
		}
		return [$bytes, $expectedParagraph];
	}
}
