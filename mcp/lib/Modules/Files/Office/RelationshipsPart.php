<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office;

use XMLReader;

/**
 * One OPC relationships part (`_rels/*.rels`), read the way ECMA-376 Part 2 asks: markup compatibility (Part 3) is
 * applied before the content is checked. Elements of namespaces the root lists in mc:Ignorable are dropped (their
 * attributes are never read), and mc:AlternateContent keeps its first mc:Choice whose Requires are all understood,
 * that is the OPC relationships namespace, or else its mc:Fallback. What is left must be OPC Relationship elements under
 * an OPC Relationships root; anything else, or a namespace the root lists in mc:MustUnderstand, is refused, so a list
 * never comes back silently empty.
 */
final class RelationshipsPart {
	/** Namespace of OPC relationship parts, the same in transitional and Strict packages. */
	public const NS = 'http://schemas.openxmlformats.org/package/2006/relationships';
	private const MCE = 'http://schemas.openxmlformats.org/markup-compatibility/2006';

	/** @var list<string> namespaces whose elements are dropped */
	private array $ignorable = [];

	/** @var list<array{id:string,type:string,target:string,external:bool}> relationships read so far */
	private array $out = [];

	/** @param string $base directory of the source part, '' for the package itself */
	private function __construct(private string $base) {
	}

	/**
	 * @param string $xml the relationships part
	 * @param string $base directory of the source part, '' for the package itself
	 * @return list<array{id:string,type:string,target:string,external:bool}> its relationships, in document order, with
	 *                                                                         internal targets resolved to part names
	 * @throws OfficeRefusal when the part is unsafe, not OPC once markup compatibility is applied, has a target outside the
	 *         package ({@see OfficeRefusal::MALFORMED}), or holds more than {@see OfficeLimits::MAX_RELATIONSHIPS}
	 */
	public static function read(string $xml, string $base): array {
		$part = new self($base);
		return OfficeXml::stream($xml, static function (XMLReader $reader) use ($part): array {
			while ($reader->read() && $reader->nodeType !== XMLReader::ELEMENT) {
			}
			if ($reader->namespaceURI !== self::NS || $reader->localName !== 'Relationships') {
				throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'relationships');
			}
			$part->ignorable = self::namespaces($reader, 'Ignorable');
			foreach (self::namespaces($reader, 'MustUnderstand') as $required) {
				if ($required !== self::NS) { // a namespace we must understand and do not
					throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'relationships');
				}
			}
			if (!$reader->isEmptyElement) {
				$part->children($reader);
			}
			while ($reader->read()) { // to the end, so malformed XML after the list still refuses
			}
			return $part->out;
		});
	}

	/** @param XMLReader $reader on a container element with content: its children are read up to its end */
	private function children(XMLReader $reader): void {
		$depth = $reader->depth;
		while ($reader->read() && !($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth)) {
			if ($reader->nodeType !== XMLReader::ELEMENT) {
				continue;
			}
			if ($reader->namespaceURI === self::NS && $reader->localName === 'Relationship') {
				$this->relationship($reader);
			} elseif ($reader->namespaceURI === self::MCE && $reader->localName === 'AlternateContent') {
				$this->alternate($reader);
			} elseif (in_array($reader->namespaceURI, $this->ignorable, true)) {
				self::skip($reader);
			} else {
				throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'relationships');
			}
		}
	}

	/** @param XMLReader $reader on mc:AlternateContent: the first understood Choice is read, or else the Fallback */
	private function alternate(XMLReader $reader): void {
		if ($reader->isEmptyElement) {
			return;
		}
		$depth = $reader->depth;
		$taken = false;
		while ($reader->read() && !($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth)) {
			if ($reader->nodeType !== XMLReader::ELEMENT) {
				continue;
			}
			$choice = $reader->namespaceURI === self::MCE && $reader->localName === 'Choice';
			$fallback = $reader->namespaceURI === self::MCE && $reader->localName === 'Fallback';
			if (!$choice && !$fallback && !in_array($reader->namespaceURI, $this->ignorable, true)) {
				throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'relationships');
			}
			if (!$taken && ($fallback || ($choice && self::understood($reader)))) {
				$taken = true;
				if (!$reader->isEmptyElement) {
					$this->children($reader);
				}
			} else {
				self::skip($reader);
			}
		}
	}

	/** @param XMLReader $reader on an OPC Relationship element */
	private function relationship(XMLReader $reader): void {
		if (count($this->out) >= OfficeLimits::MAX_RELATIONSHIPS) { // refused before one more is kept
			throw new OfficeRefusal(OfficeRefusal::TOO_LARGE, 'relationships');
		}
		$external = $reader->getAttribute('TargetMode') === 'External';
		$target = (string)$reader->getAttribute('Target');
		$this->out[] = ['id' => (string)$reader->getAttribute('Id'), 'type' => (string)$reader->getAttribute('Type'), 'external' => $external,
			'target' => $external ? $target : self::resolve($this->base, $target)];
		self::skip($reader);
	}

	/**
	 * @param XMLReader $reader on mc:Choice
	 * @return bool whether every prefix in its Requires names the OPC relationships namespace, the only one understood here
	 */
	private static function understood(XMLReader $reader): bool {
		$prefixes = preg_split('/\s+/', trim((string)$reader->getAttribute('Requires')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
		foreach ($prefixes as $prefix) {
			if ($reader->lookupNamespace($prefix) !== self::NS) {
				return false;
			}
		}
		return $prefixes !== [];
	}

	/**
	 * @param XMLReader $reader on the root element
	 * @param string $attribute mc:Ignorable or mc:MustUnderstand
	 * @return list<string> the namespaces its prefixes name
	 */
	private static function namespaces(XMLReader $reader, string $attribute): array {
		$prefixes = preg_split('/\s+/', trim((string)$reader->getAttributeNs($attribute, self::MCE)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
		return array_values(array_filter(array_map(static fn (string $prefix): ?string => $reader->lookupNamespace($prefix), $prefixes)));
	}

	/** @param XMLReader $reader on an element: its content is passed over, up to its end */
	private static function skip(XMLReader $reader): void {
		if ($reader->isEmptyElement) {
			return;
		}
		$depth = $reader->depth;
		while ($reader->read() && !($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth)) {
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
