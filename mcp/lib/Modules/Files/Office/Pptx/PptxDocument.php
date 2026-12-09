<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Pptx;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Extraction\TextExtractor;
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
		$maxFileBytes = min($maxFileBytes, PptxEditLimits::MAX_ARCHIVE_BYTES);
		if (strlen($bytes) > $maxFileBytes) {
			throw new ToolFailure(TextExtractor::tooLarge($maxFileBytes));
		}
		$partBudget = PptxEditLimits::partBudget(strlen($bytes));
		$cleanReplace = PptxParagraph::validateText($find, $replace);
		$package = $this->open($bytes);
		unset($bytes); // The open package owns a temporary copy.
		try {
			$package->assertNoCompatibility();
			if ($package->signed()) {
				throw new ToolFailure(OfficePptxMessages::signed());
			}
			$budget = new PptxScanBudget($package, $slide !== null, $partBudget);
			foreach ($package->entries() as $entry) {
				if (str_ends_with($entry['name'], '.rels')) {
					$budget->read($entry['name']);
				}
			}
			$slides = PptxSlides::resolve($package, $budget);
			$macros = $package->macros();
			if ($slide !== null && ($slide < 1 || $slide > count($slides))) {
				throw new ToolFailure(OfficePptxMessages::slideOutOfRange($slide, count($slides)));
			}
			$scan = $this->scan($budget, $slides, $slide, $notes, $find, $cleanReplace);
			$matches = $scan['matches'];
			if ($matches === []) {
				if ($scan['table']) { throw new ToolFailure(OfficePptxMessages::tableUnsupported()); }
				if ($scan['crossedInline']) { throw new ToolFailure(OfficePptxMessages::crossesInline()); }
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
			[$rewritten, $expectedParagraph] = $this->rewrite($package, $selected, $find, $cleanReplace, $maxFileBytes, $partBudget);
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
			throw new ToolFailure(OfficePptxMessages::refusal($e));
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
		if (strlen($bytes) > PptxEditLimits::MAX_ARCHIVE_BYTES) {
			return false;
		}
		$package = $this->packages->open($bytes);
		try {
			$package->assertNoCompatibility();
			if (!$package->has($part)) {
				return false;
			}
			$xml = $package->part($part);
			PptxEditLimits::assertFitsArchive(PptxEditLimits::check($xml), PptxEditLimits::partBudget(strlen($bytes)));
			$dom = OfficeXml::dom($xml);
			unset($xml);
			$root = $dom->documentElement;
			if ($root === null || !PptxSlides::isPartRoot($root->namespaceURI, $root->localName, $isNotes)) {
				return false;
			}
			$xpath = PptxSlides::xpath($dom);
			$shapes = PptxSlides::shapes($xpath, $isNotes);
			$paragraph = isset($shapes[$shapeIndex]) ? PptxSlides::paragraphAt($xpath, $shapes[$shapeIndex], $paragraphIndex) : null;
			return $paragraph !== null && PptxParagraph::matchesText($paragraph, $expectedParagraph);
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
			throw new ToolFailure(OfficePptxMessages::refusal($e));
		}
	}

	/**
	 * @param PptxScanBudget $budget shared search admission budget
	 * @param list<array{number:int,part:string,notes:?string}> $slides slides in presentation order
	 * @param int|null $slideFilter optional 1-based slide filter
	 * @param bool $includeNotes whether to scan speaker notes
	 * @param string $find validated search text
	 * @param string $replace neutralized replacement text
	 * @return array<string,mixed> streamed matches and boundary flags
	 */
	private function scan(
		PptxScanBudget $budget,
		array $slides,
		?int $slideFilter,
		bool $includeNotes,
		string $find,
		string $replace,
	): array {
		$out = ['matches' => [], 'crossedField' => false, 'crossedParagraph' => false, 'crossedInline' => false, 'table' => false];
		$paragraphs = 0;
		foreach ($slides as $slide) {
			if ($slideFilter !== null && $slide['number'] !== $slideFilter) { continue; }
			$targets = [['part' => $slide['part'], 'location' => 'slide', 'isNotes' => false]];
			if ($includeNotes && $slide['notes'] !== null) { $targets[] = ['part' => $slide['notes'], 'location' => 'notes', 'isNotes' => true]; }
			foreach ($targets as $target) {
				$number = $slide['number'];
				$isNotes = $target['isNotes'];
				$filtered = $slideFilter !== null;
				$xml = $budget->read($target['part'], $number, $isNotes);
				$scan = PptxScan::part($xml, $isNotes, $find, $replace, $number, $filtered);
				unset($xml);
				$paragraphs += $scan['paragraphs'];
				if ($paragraphs > PptxEditLimits::MAX_PARAGRAPHS) {
					throw new ToolFailure(OfficePptxMessages::scanParagraphsTooMany($number, $isNotes, $filtered));
				}
				foreach (['crossedField', 'crossedParagraph', 'crossedInline', 'table'] as $flag) { $out[$flag] = $out[$flag] || $scan[$flag]; }
				foreach ($scan['matches'] as $hit) {
					if (count($out['matches']) >= PptxParagraph::MAX_OCCURRENCES) { throw new ToolFailure(OfficePptxMessages::tooManyOccurrences()); }
					$out['matches'][] = $hit + ['occurrence' => count($out['matches']) + 1, 'slide' => $slide['number'],
						'location' => $target['location'], 'part' => $target['part'], 'before' => $find, 'after' => $replace];
				}
			}
		}
		return $out;
	}

	/**
	 * Rewrites only the single targeted XML part and reassembles the package byte-preservingly.
	 *
	 * @param OfficePackage $package open original package
	 * @param array<string, mixed> $selected chosen match metadata
	 * @param string $find validated search text
	 * @param string $replace neutralized replacement text
	 * @param int $maxFileBytes effective file size ceiling
	 * @param int $partBudget weighted limit for XML given the input archive size
	 * @return array{0:string,1:string} rewritten PPTX archive bytes and resulting paragraph text
	 */
	private function rewrite(
		OfficePackage $package,
		array $selected,
		string $find,
		string $replace,
		int $maxFileBytes,
		int $partBudget,
	): array {
		$part = (string)$selected['part'];
		$dom = OfficeXml::dom($package->part($part));
		$xpath = PptxSlides::xpath($dom);
		$shapes = PptxSlides::shapes($xpath, $selected['location'] === 'notes');
		$shape = $shapes[(int)$selected['shapeIndex']] ?? null;
		$paragraph = $shape === null ? null : PptxSlides::paragraphAt($xpath, $shape, (int)$selected['paragraphIndex']);
		if ($shape === null || $paragraph === null || $selected['shapeIdentity'] !== PptxSlides::shapeIdentity(
			(string)$xpath->evaluate('string(p:nvSpPr/p:cNvPr/@id)', $shape),
			(string)$xpath->evaluate('string(p:nvSpPr/p:cNvPr/@name)', $shape),
		)) {
			throw new ToolFailure(OfficePptxMessages::verificationFailed());
		}
		$expectedParagraph = PptxParagraph::apply($paragraph, $find, $replace, $selected['matchStart'], $selected['paragraphHash']);
		$newXml = $dom->saveXML();
		if (!is_string($newXml)) {
			throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'serialize');
		}
		unset($paragraph, $shape, $shapes, $xpath, $dom);
		PptxEditLimits::assertFitsArchive(PptxEditLimits::check($newXml), $partBudget);
		$bytes = $this->packages->rewrite($package, [$part => $newXml]);
		unset($newXml);
		if (strlen($bytes) > $maxFileBytes) {
			throw new ToolFailure(TextExtractor::tooLarge($maxFileBytes));
		}
		if (!$this->verifyParagraph($bytes, $part, $selected['location'] === 'notes', (int)$selected['shapeIndex'], (int)$selected['paragraphIndex'], $expectedParagraph)) {
			throw new ToolFailure(OfficePptxMessages::verificationFailed());
		}
		return [$bytes, $expectedParagraph];
	}
}
