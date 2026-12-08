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
		try { $package = $this->packages->open($bytes); }
		catch (OfficeRefusal $e) { throw new ToolFailure(\OCA\Mcp\Modules\Files\Extraction\OfficeRefusals::notice($e) ?? Translator::t('The Office document is encrypted, malformed, unsafe or exceeds the package limits.')); }
		try {
			if ($package->signed() || $package->trackedChanges()) { throw new ToolFailure(Translator::t('Signed DOCX files and documents with tracked changes cannot be edited.')); }
			if (!$package->has('word/document.xml') || !in_array($package->contentType('word/document.xml'), ['application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml', 'application/vnd.ms-word.document.macroEnabled.main+xml'], true)) {
				throw new ToolFailure(Translator::t('The file is not a supported DOCX document.'));
			}
			$matches = [];
			$selected = null;
			foreach ($package->entries() as $entry) {
				$name = $entry['name'];
				if ($name !== 'word/document.xml' && preg_match('#^word/(header|footer)[^/]*\.xml$#D', $name) !== 1) { continue; }
				$part = new DocxText($package->part($name));
				foreach ($part->matches($find) as $local => $match) {
					if (count($matches) >= 100) { throw new ToolFailure(Translator::t('Too many DOCX matches; use a more specific search (maximum 100).')); }
					$matches[] = ['occurrence' => count($matches) + 1, 'part' => $name, 'context' => TextNeutralizer::clean($match['context'])];
					if (count($matches) === ($occurrence ?? 1)) { $selected = [$name, $local]; }
				}
			}
			if ($matches === []) { throw new ToolFailure(Translator::t('The requested text was not found in the DOCX.')); }
			if ($occurrence !== null && ($occurrence < 1 || $occurrence > count($matches))) { throw new ToolFailure(Translator::t('DOCX occurrence is out of range.')); }
			$result = ['occurrences' => $matches, 'count' => count($matches), 'before' => $find, 'after' => $replace, 'occurrence' => $occurrence ?? (count($matches) === 1 ? 1 : null), 'macros_preserved' => $package->macros()];
			if ($result['occurrence'] === null) { return $result + ['bytes' => null, 'requires_occurrence' => true]; }
			[$name, $local] = $selected;
			$part = new DocxText($package->part($name));
			$part->replace($find, $replace, $local);
			$bytes = $this->packages->rewrite($package, [$name => $part->xml()]);
			// Validate the candidate against the package ceilings before any Files effect.
			$check = $this->packages->open($bytes);
			$check->close();
			return $result + ['bytes' => $bytes, 'requires_occurrence' => false];
		} catch (OfficeRefusal $e) {
			throw new ToolFailure(\OCA\Mcp\Modules\Files\Extraction\OfficeRefusals::notice($e) ?? Translator::t('The Office document is encrypted, malformed, unsafe or exceeds the package limits.'));
		} finally { $package->close(); }
	}
}
