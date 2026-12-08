<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files\Office\Docx;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Extraction\TextNeutralizer;
use OCA\Mcp\Modules\Files\Extraction\OfficeRefusals;
use OCA\Mcp\Modules\Files\Office\OfficePackage;
use OCA\Mcp\Modules\Files\Office\OfficePackages;
use OCA\Mcp\Modules\Files\Office\OfficeRefusal;
/** Searches all editable Word stories and rewrites exactly one explicitly selected occurrence. */
final class DocxReplacement {
	/** @param OfficePackages $packages bounded OOXML codec */
	public function __construct(private OfficePackages $packages) {}
	/** @param string $bytes stored DOCX @param string $find search @param string $replace replacement @param ?int $occurrence one-based choice @return array<string,mixed> candidate and preview */
	public function build(string $bytes, string $find, string $replace, ?int $occurrence): array {
		if (strlen($find) > 16384 || strlen($replace) > 65536 || !mb_check_encoding($replace, 'UTF-8') || preg_match('/[\x{FFFE}\x{FFFF}]/u', $replace)) {
			throw new ToolFailure(Translator::t('DOCX search or replacement text is invalid or too large.'));
		}
		$replace = TextNeutralizer::clean($replace);
		if (strpbrk($replace, "\n\t") !== false) { throw new ToolFailure(Translator::t('DOCX replacement text cannot contain paragraph breaks or tabs.')); }
		if (strlen($bytes) > DocxPreflight::MAX_STORED_BYTES) { DocxPreflight::tooLarge(); }
		try { $package = $this->packages->open($bytes); }
		catch (OfficeRefusal $e) { throw new ToolFailure(OfficeRefusals::notice($e) ?? Translator::t('The Office document is encrypted, malformed, unsafe or exceeds the package limits.')); }
		try {
			$package->assertNoCompatibility();
			if ($package->signed()) { throw new ToolFailure(Translator::t('Signed DOCX files and documents with tracked changes cannot be edited.')); }
			[$totalBytes, $scannedBytes] = self::admitDirectory($package);
			$units = $package->has('[Content_Types].xml') ? DocxPreflight::inspect($package->part('[Content_Types].xml'), false) : 0;
			if (!$package->has('word/document.xml') || !in_array(strtolower($package->contentType('word/document.xml')), ['application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml', 'application/vnd.ms-word.document.macroenabled.main+xml'], true)) {
				throw new ToolFailure(Translator::t('The file is not a supported DOCX document.'));
			}
			$matches = [];
			$blocked = [];
			$chosen = null;
			foreach ($package->entries() as $entry) {
				$name = $entry['name'];
				if (!self::editablePart($name)) {
					if (self::revisionPart($name)) {
						$units += DocxPreflight::inspect($package->part($name), true, null, DocxPreflight::MAX_UNITS - $units);
					}
					continue;
				}
				$part = new DocxText($package->part($name), DocxPreflight::MAX_UNITS - $units);
				$units += $part->units();
				$editableIndex = 0;
				foreach ($part->matches($find) as $match) {
					if (count($matches) + count($blocked) >= 100) { throw new ToolFailure(Translator::t('Too many DOCX matches; use a more specific search (maximum 100).')); }
					$context = [
						'part' => $name,
						'text_byte' => $match['offset'] + 1,
						'context' => array_map(TextNeutralizer::clean(...), $match['context']),
					];
					if (!$match['editable']) { $blocked[] = $context + ['editable' => false, 'reason' => $match['reason']]; continue; }
					$matches[] = ['occurrence' => count($matches) + 1] + $context;
					if (count($matches) === ($occurrence ?? 1)) {
						$chosen = [$part, $name, $editableIndex, $entry['size']];
					}
					$editableIndex++;
				}
				unset($part);
			}
			if ($matches === [] && $blocked !== []) { throw new ToolFailure($blocked[0]['reason']); }
			if ($matches === []) { throw new ToolFailure(Translator::t('The requested text was not found in the DOCX.')); }
			if ($occurrence !== null && ($occurrence < 1 || $occurrence > count($matches))) { throw new ToolFailure(Translator::t('DOCX occurrence is out of range.')); }
			$result = ['occurrences' => $matches, 'uneditable_occurrences' => $blocked, 'count' => count($matches), 'before' => $find, 'after' => $replace, 'occurrence' => $occurrence ?? (count($matches) === 1 ? 1 : null), 'macros_preserved' => $package->macros()];
			if ($result['occurrence'] === null) { return $result + ['bytes' => null, 'requires_occurrence' => true]; }
			[$part, $name, $index, $size] = $chosen;
			$part->replace($find, $replace, $index, $units - $part->units(), $totalBytes - $size, $scannedBytes - $size);
			$changes = [$name => $part->xml()];
			unset($part, $chosen);
			$bytes = $this->packages->rewrite($package, $changes);
			// The shared writer validates the new ZIP. The editor also has its own stored-byte ceiling.
			if (strlen($bytes) > DocxPreflight::MAX_STORED_BYTES) { DocxPreflight::tooLarge(); }
			return $result + ['bytes' => $bytes, 'requires_occurrence' => false];
		} catch (OfficeRefusal $e) {
			if ($e->reason === OfficeRefusal::TOO_LARGE) { DocxPreflight::tooLarge(); }
			if ($e->detail === OfficeRefusal::COMPATIBILITY) {
				throw new ToolFailure(Translator::t('DOCX editing does not support markup compatibility extensions in package relationships.'));
			}
			throw new ToolFailure(OfficeRefusals::notice($e) ?? Translator::t('The Office document is encrypted, malformed, unsafe or exceeds the package limits.'));
		} finally { $package->close(); }
	}
	/**
	 * @param OfficePackage $package original package
	 * @return array{int,int} expanded archive bytes and combined bytes of all XML parsed by the editor
	 */
	private static function admitDirectory(OfficePackage $package): array {
		$total = $scanned = 0;
		foreach ($package->entries() as $entry) {
			$total += $entry['size'];
			$name = $entry['name'];
			if ($name === '[Content_Types].xml' || self::editablePart($name) || self::revisionPart($name)) {
				if ($entry['size'] > DocxPreflight::MAX_BYTES) {
					DocxPreflight::tooLarge();
				}
				$scanned += $entry['size'];
			}
			DocxPreflight::assertCombined(0, $total, $scanned);
		}
		return [$total, $scanned];
	}

	/** @param string $name archive part @return bool whether a Word part is scanned for revisions only */
	private static function revisionPart(string $name): bool {
		return preg_match('~^word/(settings|footnotes|endnotes|comments)\.xml$~D', $name) === 1;
	}

	/** @param string $name part name @return bool whether the part is an editable story */
	private static function editablePart(string $name): bool {
		return $name === 'word/document.xml' || preg_match('~^word/(header|footer)[^/]*\.xml$~D', $name) === 1;
	}

}
