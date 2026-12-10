<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Office\Docx;

use OCA\Mcp\Modules\Files\Office\Docx\DocxPreflight;
use OCA\Mcp\Modules\Files\Office\OfficeLimits;
use OCA\Mcp\Tests\Unit\Modules\Files\Office\OoxmlFixture;

/** Builds ZIP fixtures outside the PHP process whose RSS the regression measures. */
final class DocxMemoryFixture {
	private const TEXT_OPEN = '<w:p><w:r><w:t>';
	private const TEXT_CLOSE = '</w:t></w:r></w:p>';
	private const NEEDLE_RUN = self::TEXT_OPEN . 'Needle target' . self::TEXT_CLOSE;

	private function __construct() {}

	/**
	 * @param string $path preallocated fixture path
	 * @param string $case XML or media composition
	 * @param bool $over whether to exceed the admission budget
	 * @return array{xml_bytes:int,expanded_bytes:int,stored_bytes:int,largest_media_bytes:int} recorded fixture sizes
	 */
	public static function write(string $path, string $case, bool $over): array {
		$parts = $case === 'large-media-entities' ? self::denseMediaPackage($over) : self::package($case, $over);
		$xmlBytes = $largestMediaBytes = $expanded = 0;
		$store = [];
		foreach ($parts as $name => $part) {
			$size = strlen($part);
			$expanded += $size;
			if ($name === '[Content_Types].xml' || preg_match('~^word/(document|header\d+|footer\d+)\.xml$~D', $name)) {
				$xmlBytes += $size;
			}
			if (str_starts_with($name, 'word/media/')) {
				$largestMediaBytes = max($largestMediaBytes, $size);
			}
			if (!str_starts_with($case, 'large-') && !str_ends_with($name, '.bin')) {
				$store[$name] = 1;
			}
		}
		$raw = OoxmlFixture::zip($parts, $store);
		if (file_put_contents($path, $raw) !== strlen($raw)) {
			throw new \RuntimeException('Could not write the prepared DOCX fixture.');
		}
		return ['xml_bytes' => $xmlBytes, 'expanded_bytes' => $expanded, 'stored_bytes' => strlen($raw), 'largest_media_bytes' => $largestMediaBytes];
	}

	/** @param bool $over retain the near-20 MiB media entry from the review @return array<string,string> DOCX parts */
	private static function denseMediaPackage(bool $over): array {
		$parts = OoxmlFixture::docxParts(self::NEEDLE_RUN . '<w:p>' . str_repeat('<w:r><w:t>&amp;&#x41;</w:t></w:r>', 23900) . '</w:p>');
		// One near-limit DOM with entity references and two long scanned stories. Separate paragraphs keep the edit unambiguous.
		$main = $parts['word/document.xml'];
		$tail = '</w:body></w:document>';
		$storyBytes = DocxPreflight::MAX_BYTES - 10486;
		$mainText = self::largeText($storyBytes - strlen($main) - 64, true);
		$parts['word/document.xml'] = substr($main, 0, -strlen($tail)) . $mainText . $tail;
		$mediaBytes = 20 * 1024 * 1024 - 16;
		$headerPrefix = '<w:hdr xmlns:w="' . DocxPreflight::WORD . '">';
		$headerSuffix = '</w:hdr>';
		$headerTextBytes = $storyBytes - 192;
		if (!$over) {
			// Keep the largest opaque part the same and shorten the headers to just under the combined ceiling.
			$existingXml = strlen($parts['[Content_Types].xml']) + strlen($parts['word/document.xml']);
			$existingExpanded = array_sum(array_map('strlen', $parts));
			$headerBudget = 36 * 1024 * 1024 - 8192 - $existingXml - $existingExpanded - $mediaBytes;
			// Each of the two headers counts once as expanded bytes and once as scanned XML.
			$headerTextBytes = intdiv($headerBudget, 4)
				- strlen($headerPrefix . self::TEXT_OPEN . self::TEXT_CLOSE . $headerSuffix);
		}
		for ($index = 1; $index <= 2; $index++) {
			$parts["word/header$index.xml"] = $headerPrefix . self::largeText($headerTextBytes, true) . $headerSuffix;
		}
		$entropyBytes = (int)floor($mediaBytes * 0.56);
		$parts['word/media/proof.bin'] = random_bytes($entropyBytes) . str_repeat('A', $mediaBytes - $entropyBytes);
		return $parts;
	}

	/** @param string $case XML node composition @param bool $over whether to exceed a budget @return array<string,string> DOCX parts */
	private static function package(string $case, bool $over): array {
		[$fragment, $weight, $container] = match ($case) {
			'text', 'mixed' => ['<w:p><w:r><w:t>x</w:t></w:r></w:p>', 13, ''],
			'cdata' => ['<![CDATA[x]]><x/>', 5, ''],
			'comment' => ['<!---->x', 4, ''],
			'pi' => ['<?a?>x', 4, ''],
			'whitespace' => ["\n <x/>", 5, ''],
			'significant' => ["\n <x/>", 5, ' xml:space="preserve"'],
			'large-compressed', 'large-low-compression', 'large-hybrid', 'large-hybrid-attributes' => ['', 1, ''],
			'attributes' => ['<x a="" b="" c="" d=""/>', 11, ''],
		};
		$count = intdiv(DocxPreflight::MAX_UNITS, $weight) + ($over ? 1000 : -1000);
		if (in_array($case, ['cdata', 'comment', 'pi'], true)) {
			// The shared lexical guard counts the XML declaration as well when the DOM serializes the edit.
			$count = OfficeLimits::MAX_MARKUP + ($over ? 1 : -1);
		}
		$large = str_starts_with($case, 'large-');
		$hybrid = str_starts_with($case, 'large-hybrid');
		$stories = $large ? ($over && !$hybrid ? 5 : 4) : ($case === 'mixed' ? 7 : 1);
		$parts = OoxmlFixture::docxParts();
		$mainFragments = $stories === 1 ? $count : intdiv(3 * $count, 4);
		for ($i = 0; $i < $stories; $i++) {
			$root = $i === 0 ? 'document' : ($i < 4 ? 'hdr' : 'ftr');
			$name = $i === 0 ? 'document' : ($i < 4 ? 'header' . $i : 'footer' . ($i - 3));
			$body = $i === 0 ? '<w:body>' . self::NEEDLE_RUN : '';
			$tail = $i === 0 ? '</w:body>' : '';
			$ns = ' xmlns:w="' . DocxPreflight::WORD . '"';
			$storyFragments = $i === 0 ? $mainFragments : intdiv($count - $mainFragments + $stories - 2, $stories - 1);
			$dense = $i !== 0 ? '' : match ($case) {
				'large-hybrid' => str_repeat('<w:p><w:r><w:t>x</w:t></w:r></w:p>', 17000),
				'large-hybrid-attributes' => str_repeat('<x a="" b="" c="" d=""/>', 21000),
				default => '',
			};
			$text = $large ? self::largeText(DocxPreflight::MAX_BYTES - 2048 - strlen($dense), $case === 'large-compressed') : str_repeat($fragment, $storyFragments);
			$parts['word/' . $name . '.xml'] = "<w:$root$ns$container>" . $body . $dense . $text . $tail . "</w:$root>";
		}
		if ($hybrid) {
			$extra = $over ? 6 * 1024 * 1024 : 512 * 1024;
			$parts['word/media/proof.bin'] = random_bytes(2600000) . str_repeat('A', DocxPreflight::MAX_COMBINED_BYTES
				- 2 * (12 * 1024 * 1024) - 2600000 - 1024 * 1024 + $extra);
		}
		if ($case === 'mixed' && !$over) {
			for ($i = 0; $i < 3; $i++) {
				$parts["word/media/proof$i.bin"] = random_bytes(3700000) . str_repeat('A', 6540000);
			}
		}
		return $parts;
	}

	/** @param int $size plain text bytes @param bool $compressible true for repeated blocks @return string Word paragraph */
	private static function largeText(int $size, bool $compressible): string {
		if ($compressible) {
			// Repeat a block short enough for DEFLATE backreferences without exceeding the ZIP ratio ceiling.
			$block = base64_encode(random_bytes(18000));
			$text = substr(str_repeat($block, (int)ceil($size / strlen($block))), 0, $size);
		} else {
			$text = substr(base64_encode(random_bytes((int)ceil($size * 0.75))), 0, $size);
		}
		return self::TEXT_OPEN . $text . self::TEXT_CLOSE;
	}
}
