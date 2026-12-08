<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office;

use XMLReader;
use ZipArchive;

/**
 * One OOXML package (DOCX, XLSX, PPTX) opened read-only from the bytes the native node gave, after its directory passed
 * {@see OfficeLimits}: entry count, safe names, inflated size per part and in total, compression ratio. Parts are
 * inflated one at a time, within the part ceiling, and checked against the size the directory declared.
 *
 * It also answers what an editor must know before touching the package: a digital signature, tracked changes and
 * macros ({@see self::signed()}, {@see self::trackedChanges()}, {@see self::macros()}). An encrypted file is not a zip
 * and never gets here ({@see OfficePackages::open()}).
 */
final class OfficePackage {
	private const REL = 'http://schemas.openxmlformats.org/package/2006/relationships';
	private const TYPES = 'http://schemas.openxmlformats.org/package/2006/content-types';
	/** Pending revisions of WordprocessingML: an edit over any of them would accept or lose a change nobody reviewed. */
	private const REVISIONS = ['ins', 'del', 'moveFrom', 'moveTo', 'moveFromRangeStart', 'moveToRangeStart', 'cellIns', 'cellDel',
		'cellMerge', 'rPrChange', 'pPrChange', 'sectPrChange', 'tblPrChange', 'tblPrExChange', 'trPrChange', 'tcPrChange',
		'tblGridChange', 'numberingChange'];

	/** @var list<array{name:string,size:int,compressed:int,method:int,mtime:int}> entries in archive order */
	private array $entries = [];

	/** @var array{overrides:array<string,string>,defaults:array<string,string>}|null [Content_Types].xml, once indexed */
	private ?array $types = null;

	/** Whether {@see self::close()} already ran. */
	private bool $closed = false;

	/**
	 * @param ZipArchive $zip the open archive
	 * @param string $path its temporary file
	 * @param (\Closure():void)|null $discard removes that temporary file; called by {@see self::close()}
	 * @throws OfficeRefusal when the directory passes a ceiling or holds an unsafe name
	 */
	public function __construct(private ZipArchive $zip, private string $path, private ?\Closure $discard = null) {
		if ($zip->numFiles > OfficeLimits::MAX_ENTRIES) {
			throw new OfficeRefusal(OfficeRefusal::TOO_LARGE, 'entries');
		}
		$total = 0;
		$seen = [];
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$stat = $zip->statIndex($i);
			if ($stat === false) {
				throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'entry');
			}
			$name = (string)$stat['name'];
			if ($name === '' || str_starts_with($name, '/') || str_contains($name, '\\') || preg_match('#(^|/)\.\.?(/|$)#', $name) === 1
				|| isset($seen[strtolower($name)])) {
				throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'name');
			}
			$seen[strtolower($name)] = true;
			$size = (int)$stat['size'];
			$compressed = max(1, (int)$stat['comp_size']);
			$total += $size;
			if ($size > OfficeLimits::MAX_PART_BYTES || $total > OfficeLimits::MAX_TOTAL_BYTES
				|| ($size > OfficeLimits::RATIO_FROM_BYTES && intdiv($size, $compressed) > OfficeLimits::MAX_RATIO)) {
				throw new OfficeRefusal(OfficeRefusal::TOO_LARGE, 'part');
			}
			$this->entries[] = ['name' => $name, 'size' => $size, 'compressed' => (int)$stat['comp_size'],
				'method' => (int)$stat['comp_method'], 'mtime' => (int)$stat['mtime']];
		}
	}

	/** @return list<array{name:string,size:int,compressed:int,method:int,mtime:int}> the entries, in archive order */
	public function entries(): array {
		return $this->entries;
	}

	/** @param string $name part name @return bool whether the package holds it */
	public function has(string $name): bool {
		return $this->zip->locateName($name) !== false;
	}

	/**
	 * @param string $name part name, without a leading slash
	 * @return string the inflated part
	 * @throws OfficeRefusal when it is missing, larger than declared or than the part ceiling
	 */
	public function part(string $name): string {
		$index = $this->zip->locateName($name);
		$stat = $index === false ? false : $this->zip->statIndex($index);
		if ($stat === false || (int)$stat['size'] > OfficeLimits::MAX_PART_BYTES) {
			throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'missing ' . $name);
		}
		$bytes = $this->zip->getFromIndex($index, (int)$stat['size'] + 1);
		// A lying header cannot inflate past what the directory declared.
		if (!is_string($bytes) || strlen($bytes) !== (int)$stat['size']) {
			throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'size ' . $name);
		}
		return $bytes;
	}

	/**
	 * @param string $name part name
	 * @return string its content type, from the override or the default of its extension; '' when none
	 * @throws OfficeRefusal when [Content_Types].xml is missing or unsafe
	 */
	public function contentType(string $name): string {
		$types = $this->contentTypes();
		return $types['overrides'][$name] ?? $types['defaults'][strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? '';
	}

	/**
	 * [Content_Types].xml indexed once, read to its end so malformed XML anywhere refuses, and kept for later calls.
	 *
	 * @return array{overrides:array<string,string>,defaults:array<string,string>} content type per part name (without
	 *                                                                               the leading /) and per lower-case extension
	 * @throws OfficeRefusal when the part is missing or unsafe, its root is not Types, or it holds more than
	 *         {@see OfficeLimits::MAX_ENTRIES} overrides and defaults twice over ({@see OfficeRefusal::TOO_LARGE})
	 */
	public function contentTypes(): array {
		return $this->types ??= OfficeXml::stream($this->part('[Content_Types].xml'), static function (XMLReader $reader): array {
			$types = ['overrides' => [], 'defaults' => []];
			$count = 0;
			while ($reader->read()) {
				if ($reader->nodeType !== XMLReader::ELEMENT) {
					continue;
				}
				if ($reader->depth === 0 && ($reader->namespaceURI !== self::TYPES || $reader->localName !== 'Types')) {
					throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'types');
				}
				if ($reader->namespaceURI !== self::TYPES || !in_array($reader->localName, ['Override', 'Default'], true)) {
					continue;
				}
				if (++$count > 2 * OfficeLimits::MAX_ENTRIES) { // refused before one more is kept
					throw new OfficeRefusal(OfficeRefusal::TOO_LARGE, 'types');
				}
				$type = (string)$reader->getAttribute('ContentType');
				if ($reader->localName === 'Override') {
					$types['overrides'][ltrim((string)$reader->getAttribute('PartName'), '/')] ??= $type;
				} else {
					$types['defaults'][strtolower((string)$reader->getAttribute('Extension'))] ??= $type;
				}
			}
			return $types;
		});
	}

	/**
	 * Relationships of a part, with their targets resolved to part names inside the package.
	 *
	 * @param string $name source part ('' for the package itself)
	 * @return list<array{id:string,type:string,target:string,external:bool}> its relationships, in document order
	 * @throws OfficeRefusal when the relationship part is unsafe, its root or any element under it is not OPC, or past
	 *         {@see OfficeLimits::MAX_RELATIONSHIPS}
	 */
	public function relationships(string $name): array {
		$dir = $name === '' ? '' : dirname($name);
		$rels = ($dir === '' || $dir === '.' ? '' : $dir . '/') . '_rels/' . ($name === '' ? '' : basename($name)) . '.rels';
		if (!$this->has($rels)) {
			return [];
		}
		$base = $dir === '.' ? '' : $dir;
		return OfficeXml::stream($this->part($rels), static function (XMLReader $reader) use ($base): array {
			$out = [];
			while ($reader->read()) {
				// The root must be OPC Relationships: in any other namespace the list would read as empty, not as refused.
				if ($reader->nodeType === XMLReader::ELEMENT && $reader->depth === 0
					&& ($reader->namespaceURI !== self::REL || $reader->localName !== 'Relationships')) {
					throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'relationships');
				}
				if ($reader->nodeType !== XMLReader::ELEMENT || $reader->depth === 0) {
					continue;
				}
				// Every element under the root is an OPC Relationship: one in another namespace would vanish from the list.
				if ($reader->namespaceURI !== self::REL || $reader->localName !== 'Relationship') {
					throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'relationships');
				}
				if (count($out) >= OfficeLimits::MAX_RELATIONSHIPS) { // refused before one more is kept
					throw new OfficeRefusal(OfficeRefusal::TOO_LARGE, 'relationships');
				}
				$external = $reader->getAttribute('TargetMode') === 'External';
				$target = (string)$reader->getAttribute('Target');
				$out[] = ['id' => (string)$reader->getAttribute('Id'), 'type' => (string)$reader->getAttribute('Type'), 'external' => $external,
					'target' => $external ? $target : self::resolve($base, $target)];
			}
			return $out;
		});
	}

	/** @return bool whether the package carries a digital signature, which any edit would invalidate */
	public function signed(): bool {
		foreach ($this->entries as $entry) {
			if (str_starts_with(strtolower($entry['name']), '_xmlsignatures/')) {
				return true;
			}
		}
		return false;
	}

	/** @return bool whether the package carries macros (a VBA project or a macro-enabled content type) */
	public function macros(): bool {
		foreach ($this->entries as $entry) {
			if (str_ends_with(strtolower($entry['name']), 'vbaproject.bin')) {
				return true;
			}
		}
		return $this->has('[Content_Types].xml') && stripos($this->part('[Content_Types].xml'), 'macroEnabled') !== false;
	}

	/**
	 * Whether a DOCX tracks changes (w:trackRevisions on in its settings: no w:val, or one other than false, 0 or off) or
	 * holds pending revisions in any text part: the body, headers, footers, footnotes, endnotes and comments. Revisions are insertions, deletions and moves of text or
	 * table cells and changes of run, paragraph, section, table, row, cell, grid or numbering properties. Every part is
	 * streamed, never loaded as a DOM.
	 *
	 * @return bool whether any is found; false for other packages
	 * @throws OfficeRefusal when a part is unsafe
	 */
	public function trackedChanges(): bool {
		if ($this->has('word/settings.xml') && self::holds($this->part('word/settings.xml'), ['trackRevisions'])) {
			return true;
		}
		foreach ($this->entries as $entry) {
			if (preg_match('~^word/(document|header\d*|footer\d*|footnotes|endnotes|comments)\.xml$~', $entry['name']) === 1
				&& self::holds($this->part($entry['name']), self::REVISIONS)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param string $xml a WordprocessingML part
	 * @param list<string> $names local names in the w: namespace
	 * @return bool whether it holds one of those elements; reading stops at the first
	 */
	private static function holds(string $xml, array $names): bool {
		return OfficeXml::stream($xml, static function (XMLReader $reader) use ($names): bool {
			while ($reader->read()) {
				// An on/off element turned off (w:val false, 0 or off, as w:trackRevisions may be) does not count.
				if ($reader->nodeType === XMLReader::ELEMENT && $reader->depth === 0) {
					OoxmlNamespaces::assertRoot($reader, OoxmlNamespaces::WORD);
				}
				if ($reader->nodeType === XMLReader::ELEMENT && OoxmlNamespaces::is((string)$reader->namespaceURI, OoxmlNamespaces::WORD) && in_array($reader->localName, $names, true)
					&& !in_array(strtolower((string)$reader->getAttributeNs('val', (string)$reader->namespaceURI)), ['false', '0', 'off'], true)) {
					return true;
				}
			}
			return false;
		});
	}

	/**
	 * @return string the package's temporary file on the server (a copy of the bytes it was opened from, never a Files
	 *                node), for {@see OfficePackages::rewrite()} to copy; gone once the package is closed
	 */
	public function file(): string {
		return $this->path;
	}

	/** Closes the archive and has its temporary file removed by whoever made it; a second call does nothing. */
	public function close(): void {
		if ($this->closed) {
			return;
		}
		$this->closed = true;
		@$this->zip->close();
		if ($this->discard !== null) {
			($this->discard)();
		}
	}

	/**
	 * @param string $dir directory of the source part, '' for the root
	 * @param string $target relationship target, relative or absolute within the package
	 * @return string the part name
	 * @throws OfficeRefusal when the target leaves the package
	 */
	private static function resolve(string $dir, string $target): string {
		$path = str_starts_with($target, '/') ? ltrim($target, '/') : ($dir === '' ? $target : $dir . '/' . $target);
		$parts = [];
		foreach (explode('/', $path) as $segment) {
			if ($segment === '' || $segment === '.') {
				continue;
			}
			if ($segment === '..') {
				if ($parts === []) {
					throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'target');
				}
				array_pop($parts);
				continue;
			}
			$parts[] = $segment;
		}
		return implode('/', $parts);
	}
}
