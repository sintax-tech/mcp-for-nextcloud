<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Pptx;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Office\OfficeXml;
use OCA\Mcp\Modules\Files\Presentation\OfficePptxMessages;
use XMLReader;

/** Resolves declared MIME types once per presentation, indexing only names and extensions used by the ZIP. */
final class PptxPartTypes {
	private const NAMESPACE = 'http://schemas.openxmlformats.org/package/2006/content-types';

	/** @param array<string,string> $overrides types by part @param array<string,string> $defaults types by extension */
	private function __construct(private readonly array $overrides, private readonly array $defaults) {}

	/** @param string $xml preflighted content types manifest @param list<string> $parts ZIP member names @return self type lookup */
	public static function read(string $xml, array $parts): self {
		$names = array_fill_keys($parts, true);
		$extensions = array_fill_keys(array_map(self::extension(...), $parts), true);

		return OfficeXml::stream($xml, static function (XMLReader $reader) use ($names, $extensions): self {
			$overrides = [];
			$defaults = [];
			while ($reader->read()) {
				if ($reader->nodeType !== XMLReader::ELEMENT) {
					continue;
				}
				if ($reader->depth === 0 && ($reader->namespaceURI !== self::NAMESPACE || $reader->localName !== 'Types')) {
					throw new ToolFailure(OfficePptxMessages::unexpectedStructure());
				}
				if ($reader->depth !== 1 || $reader->namespaceURI !== self::NAMESPACE) {
					continue;
				}
				if ($reader->localName === 'Override') {
					$name = ltrim((string)$reader->getAttribute('PartName'), '/');
					if (isset($names[$name])) {
						self::add($overrides, $name, (string)$reader->getAttribute('ContentType'));
					}
				} elseif ($reader->localName === 'Default') {
					$extension = strtolower((string)$reader->getAttribute('Extension'));
					if (isset($extensions[$extension])) {
						self::add($defaults, $extension, (string)$reader->getAttribute('ContentType'));
					}
				}
			}
			return new self($overrides, $defaults);
		});
	}

	/** @param string $part ZIP member name @return string declared MIME type, or empty when absent */
	public function of(string $part): string {
		return $this->overrides[$part] ?? $this->defaults[self::extension($part)] ?? '';
	}

	/** @param array<string,string> $types current declarations @param string $key part or extension @param string $type MIME type */
	private static function add(array &$types, string $key, string $type): void {
		if (isset($types[$key])) {
			throw new ToolFailure(OfficePptxMessages::unexpectedStructure());
		}
		$types[$key] = $type;
	}

	/** @param string $part ZIP member name @return string normalized file extension */
	private static function extension(string $part): string {
		return strtolower(pathinfo($part, PATHINFO_EXTENSION));
	}
}
