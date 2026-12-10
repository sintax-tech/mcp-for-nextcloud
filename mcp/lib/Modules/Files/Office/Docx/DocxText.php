<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Docx;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Office\OfficeXml;

/** Searches a Word story in streaming text, then changes the selected runs in a single DOM. */
final class DocxText {
	private DocxProjection $projection;
	private ?string $edited = null;

	/** @param string $source Word story as stored @param int $unitLimit remaining package budget */
	public function __construct(private string $source, int $unitLimit = DocxPreflight::MAX_UNITS) {
		$this->projection = DocxProjection::read($source, true, $unitLimit);
	}

	/** @param string $find nonempty text @return list<array{offset:int,context:array{left:string,match:string,right:string},editable:bool,reason:?string}> occurrences in document order */
	public function matches(string $find): array {
		if ($find === '' || !mb_check_encoding($find, 'UTF-8')) {
			throw new ToolFailure(Translator::t('Find text must be nonempty UTF-8.'));
		}
		if (strpbrk($find, "\r\n\t") !== false) {
			throw new ToolFailure(Translator::t('Find text cannot contain line breaks, tabs or positional tabs.'));
		}
		$text = $this->projection->text();
		$found = [];
		$offset = 0;
		$length = strlen($find);
		while (($at = strpos($text, $find, $offset)) !== false) {
			if (count($found) >= 100) {
				throw new ToolFailure(Translator::t('Too many DOCX matches; use a more specific search (maximum 100).'));
			}
			$offset = $at + $length;
			$reason = $this->projection->refusal($at, $offset);
			$left = max(0, $at - 80);
			while ($left < $at && (ord($text[$left]) & 0xC0) === 0x80) {
				$left++;
			}
			$context = [
				'left' => mb_strcut($text, $left, $at - $left, 'UTF-8'),
				'match' => mb_strcut($find, 0, 128, 'UTF-8') . ($length > 128 ? '…' : ''),
				'right' => mb_strcut($text, $offset, 80, 'UTF-8'),
			];
			$found[] = ['editable' => $reason === null, 'reason' => $reason, 'offset' => $at, 'context' => $context];
		}
		return $found;
	}

	/**
	 * @param string $find snippet
	 * @param string $replace clean replacement
	 * @param int $index zero-based editable occurrence
	 * @param int $otherUnits combined allocation units of every other part
	 * @param int $otherBytes expanded bytes of every other archive entry
	 * @param int $otherScannedBytes XML bytes of every other scanned part
	 * @return void
	 */
	public function replace(string $find, string $replace, int $index, int $otherUnits = 0, int $otherBytes = 0, int $otherScannedBytes = 0): void {
		$matches = array_values(array_filter($this->matches($find), static fn (array $match): bool => $match['editable']));
		$match = $matches[$index] ?? throw new ToolFailure(Translator::t('DOCX occurrence is out of range.'));
		$start = $match['offset'];
		$end = $start + strlen($find);
		$spans = $this->projection->cover($start, $end);
		$dom = OfficeXml::dom($this->source);
		$next = 0;
		foreach ($dom->getElementsByTagNameNS(DocxPreflight::WORD, 't') as $ordinal => $node) {
			$span = $spans[$next];
			if ($ordinal !== $span['index']) {
				continue;
			}
			$text = $node->textContent;
			$prefix = substr($text, 0, max(0, $start - $span['start']));
			$suffix = substr($text, min(strlen($text), $end - $span['start']));
			$node->textContent = $prefix . ($next === 0 ? $replace : '') . $suffix;
			$node->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
			if (++$next === count($spans)) {
				break;
			}
		}
		$xml = $dom->saveXML();
		unset($node, $dom);
		if ($xml === false) {
			throw new ToolFailure(Translator::t('The edited DOCX text could not be verified. Nothing was written.'));
		}
		DocxPreflight::assertCombined($otherUnits, $otherBytes + strlen($xml), $otherScannedBytes + strlen($xml));
		$text = $this->projection->text();
		$expected = substr($text, 0, $start) . $replace . substr($text, $end);
		DocxProjection::verify($xml, $expected, DocxPreflight::MAX_UNITS - $otherUnits);
		$this->edited = $xml;
	}

	/** @return int original story allocation units */
	public function units(): int { return $this->projection->units(); }

	/** @return string verified edited XML, or the untouched source */
	public function xml(): string { return $this->edited ?? $this->source; }
}
