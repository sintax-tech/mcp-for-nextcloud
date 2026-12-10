<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Pptx;

use DOMDocument;
use DOMElement;
use DOMXPath;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Extraction\TextNeutralizer;
use OCA\Mcp\Modules\Files\Office\OfficePackage;
use OCA\Mcp\Modules\Files\Office\OfficePartKind;
use OCA\Mcp\Modules\Files\Office\OfficeRefusal;
use OCA\Mcp\Modules\Files\Office\OfficeXml;
use OCA\Mcp\Modules\Files\Office\OoxmlNamespaces;
use OCA\Mcp\Modules\Files\Presentation\OfficePptxMessages;

/**
 * Resolves PPTX slides and speaker notes in presentation order and locates editable shapes (`p:sp`/`p:txBody`).
 */
final class PptxSlides {
	private const PRESENTATION = 'http://schemas.openxmlformats.org/presentationml/2006/main';
	private const DRAWING = 'http://schemas.openxmlformats.org/drawingml/2006/main';
	private const DOC = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
	/** Notes placeholders that belong to page chrome rather than speaker notes. */
	private const NOT_NOTES = ['sldNum', 'dt', 'ftr', 'hdr', 'sldImg'];
	/** Accepted file extensions for PowerPoint OOXML packages. */
	private const EXTENSIONS = ['pptx', 'pptm'];

	/** Static helper only. */
	private function __construct() {
	}

	/**
	 * @param string $path normalized file path
	 * @return bool whether the file extension identifies an OOXML PowerPoint presentation
	 */
	public static function isSupportedName(string $path): bool {
		return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::EXTENSIONS, true);
	}

	/**
	 * Resolves slides and their optional notes slides in presentation order from `ppt/presentation.xml`.
	 *
	 * @param OfficePackage $package open presentation package
	 * @param PptxScanBudget $budget shared search admission budget
	 * @return list<array{number:int,part:string,notes:?string}> slides in presentation order
	 * @throws ToolFailure when the package is not a valid PresentationML presentation
	 */
	public static function resolve(OfficePackage $package, PptxScanBudget $budget): array {
		$main = OfficePartKind::firstTarget($package->relationships(''), 'officeDocument');
		if ($main === null || !$package->has($main)) {
			throw new ToolFailure(OfficePptxMessages::notPptx());
		}
		$dom = OfficeXml::dom($budget->read($main));
		$root = $dom->documentElement;
		if ($root instanceof DOMElement && $root->localName === 'presentation'
			&& OoxmlNamespaces::isStrict((string)$root->namespaceURI, OoxmlNamespaces::PRESENTATION)) {
			throw new ToolFailure(OfficePptxMessages::strictPresentation());
		}
		PptxPartTypes::assertUnambiguous($budget->read('[Content_Types].xml'), array_column($package->entries(), 'name'));
		$contentType = $package->contentType($main);
		if (!$root instanceof DOMElement || $root->namespaceURI !== self::PRESENTATION || $root->localName !== 'presentation'
			|| (stripos($contentType, 'presentation') === false && stripos($contentType, 'slideshow') === false)) {
			throw new ToolFailure(OfficePptxMessages::notPptx());
		}
		$byId = [];
		foreach ($package->relationships($main) as $rel) {
			if (isset($byId[$rel['id']])) {
				throw new ToolFailure(OfficePptxMessages::unexpectedStructure());
			}
			$byId[$rel['id']] = $rel;
		}
		$out = [];
		$number = 0;
		$seenParts = [];
		foreach ($dom->getElementsByTagNameNS(self::PRESENTATION, 'sldId') as $slide) {
			if (!$slide instanceof DOMElement) {
				continue;
			}
			$rel = $byId[$slide->getAttributeNS(self::DOC, 'id')] ?? null;
			$part = self::target($package, $rel, OfficePartKind::SLIDE);
			self::claimPart($part, $seenParts);
			$number++;
			$notesPart = null;
			foreach ($package->relationships($part) as $rel) {
				if (OfficePartKind::of($rel, [OfficePartKind::NOTES]) !== OfficePartKind::NOTES) {
					continue;
				}
				if ($notesPart !== null) {
					throw new ToolFailure(OfficePptxMessages::unexpectedStructure());
				}
				$notesPart = self::target($package, $rel, OfficePartKind::NOTES);
				self::claimPart($notesPart, $seenParts);
			}
			$out[] = ['number' => $number, 'part' => $part, 'notes' => $notesPart];
		}
		return $out;
	}

	/** @param OfficePackage $package open package @param array{type:string,target:string,external:bool}|null $rel relationship @param string $kind expected kind */
	private static function target(OfficePackage $package, ?array $rel, string $kind): string {
		try {
			return OfficePartKind::target($package, $rel, $kind, $kind);
		} catch (OfficeRefusal $error) {
			if ($error->reason !== OfficeRefusal::MALFORMED) {
				throw $error;
			}
			throw new ToolFailure(OfficePptxMessages::unexpectedStructure());
		}
	}

	/** @param string|null $namespace XML namespace @param string $name local name @param bool $notes expected notes part */
	public static function isPartRoot(?string $namespace, string $name, bool $notes): bool {
		return $namespace === self::PRESENTATION && $name === ($notes ? 'notes' : 'sld');
	}

	/** @param string $part resolved ZIP member @param array<string,true> $seenParts already claimed slide or notes parts */
	private static function claimPart(string $part, array &$seenParts): void {
		if (isset($seenParts[$part])) {
			throw new ToolFailure(OfficePptxMessages::unexpectedStructure());
		}
		$seenParts[$part] = true;
	}

	/**
	 * @param DOMDocument $dom slide or notesSlide DOM
	 * @return DOMXPath xpath with `p` and `a` namespaces registered
	 */
	public static function xpath(DOMDocument $dom): DOMXPath {
		$xpath = new DOMXPath($dom);
		$xpath->registerNamespace('p', self::PRESENTATION);
		$xpath->registerNamespace('a', self::DRAWING);
		return $xpath;
	}

	/**
	 * @param DOMXPath $xpath slide or notesSlide xpath
	 * @param bool $isNotes whether to exclude non-notes placeholders
	 * @return list<DOMElement> editable `p:sp` shapes with a `p:txBody`, in document order
	 */
	public static function shapes(DOMXPath $xpath, bool $isNotes): array {
		$out = [];
		foreach ($xpath->query('//p:sp[p:txBody]') ?: [] as $shape) {
			if (!$shape instanceof DOMElement) {
				continue;
			}
			if ($isNotes && in_array((string)$xpath->evaluate('string(p:nvSpPr/p:nvPr/p:ph/@type)', $shape), self::NOT_NOTES, true)) {
				continue;
			}
			$out[] = $shape;
		}
		return $out;
	}

	/**
	 * @param DOMXPath $xpath slide or notesSlide xpath
	 * @param DOMElement $shape one `p:sp`
	 * @return DOMElement|null its `p:txBody` child
	 */
	public static function txBody(DOMXPath $xpath, DOMElement $shape): ?DOMElement {
		$nodes = $xpath->query('./p:txBody', $shape);
		$first = $nodes !== false ? $nodes->item(0) : null;
		return $first instanceof DOMElement ? $first : null;
	}

	/**
	 * @param DOMXPath $xpath slide or notesSlide xpath
	 * @param DOMElement $shape one `p:sp`
	 * @param int $paragraphIndex 0-based paragraph index inside its `p:txBody`
	 * @return DOMElement|null the targeted `a:p`
	 */
	public static function paragraphAt(DOMXPath $xpath, DOMElement $shape, int $paragraphIndex): ?DOMElement {
		$body = self::txBody($xpath, $shape);
		if ($body === null) {
			return null;
		}
		$nodes = $xpath->query('./a:p', $body);
		$node = $nodes !== false ? $nodes->item($paragraphIndex) : null;
		return $node instanceof DOMElement ? $node : null;
	}

	/**
	 * @param string $name raw shape name
	 * @param int $fallbackNumber 1-based fallback index when the name is blank
	 * @return string neutralized human-readable shape label
	 */
	public static function shapeName(string $name, int $fallbackNumber): string {
		$name = mb_substr(trim(TextNeutralizer::clean($name)), 0, 120, 'UTF-8');
		return $name !== '' ? $name : 'Shape ' . $fallbackNumber;
	}

	/** @param string $id raw shape ID @param string $name raw untruncated name @return string stable identity digest */
	public static function shapeIdentity(string $id, string $name): string {
		return hash('sha256', $id . "\0" . $name);
	}
}
