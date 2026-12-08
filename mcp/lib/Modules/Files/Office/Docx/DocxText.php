<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files\Office\Docx;
use DOMDocument;
use DOMNodeList;
use DOMElement;
use DOMNode;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Office\OfficeLimits;
use OCA\Mcp\Modules\Files\Office\OfficeXml;
/** Maps ordinary paragraph text onto its original runs, with explicit barriers at every unsupported construct. */
final class DocxText {
	private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
	private DOMDocument $dom;
	private DOMNodeList $nodes;
	private int $nodeIndex = 0;
	private string $text = '';
	/** @var list<array{index:int,start:int,end:int,group:int,safe:bool}> text spans */
	private array $spans = [];
	private int $group = 0;
	private int $fields = 0;
	private int $comments = 0;
	/** @param string $xml one Word part */
	public function __construct(string $xml) {
		DocxPreflight::inspect($xml);
		$this->dom = OfficeXml::dom($xml);
		$this->nodes = $this->dom->getElementsByTagNameNS(DocxPreflight::WORD, 't');
		$this->walk($this->dom, true);
	}
	/** @param string $find nonempty text @return list<array{offset:int,context:string,editable:bool,reason:?string}> occurrences in document order */
	public function matches(string $find): array {
		if ($find === '' || !mb_check_encoding($find, 'UTF-8')) { throw new ToolFailure(Translator::t('Find text must be nonempty UTF-8.')); }
		if (strpbrk($find, "\r\n\t") !== false) {
			throw new ToolFailure(Translator::t('The matching text crosses a protected DOCX boundary (field, hyperlink, comment, revision or paragraph).'));
		}
		$found = [];
		$offset = 0;
		while (($at = strpos($this->text, $find, $offset)) !== false) {
			$spans = $this->cover($at, strlen($find));
			$groups = array_unique(array_column($spans, 'group'));
			$editable = count($groups) === 1 && !in_array(false, array_column($spans, 'safe'), true);
			if (count($found) >= 100) { throw new ToolFailure(Translator::t('Too many DOCX matches; use a more specific search (maximum 100).')); }
			$found[] = ['editable' => $editable, 'reason' => $editable ? null : Translator::t('The matching text crosses a protected DOCX boundary (field, hyperlink, comment, revision or paragraph).'), 'offset' => $at, 'context' => mb_strcut($this->text, max(0, $at - 80), min(strlen($find) + 160, 1024), 'UTF-8')];
			$offset = $at + strlen($find);
		}
		return $found;
	}
	/** @param string $find snippet @param string $replace clean replacement @param int $index zero-based occurrence @return void */
	public function replace(string $find, string $replace, int $index): void {
		$matches = array_values(array_filter($this->matches($find), static fn (array $m): bool => $m['editable']));
		$match = $matches[$index] ?? throw new ToolFailure(Translator::t('DOCX occurrence is out of range.'));
		$start = $match['offset'];
		$end = $start + strlen($find);
		$spans = $this->cover($start, strlen($find));
		foreach ($spans as $i => $span) {
			$node = $this->nodes->item($span['index']);
			$value = substr($node->textContent, 0, max(0, $start - $span['start']))
				. ($i === 0 ? $replace : '') . substr($node->textContent, min(strlen($node->textContent), $end - $span['start']));
			$node->textContent = $value;
			$node->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
		}
		$this->text = substr($this->text, 0, $start) . $replace . substr($this->text, $end);
	}
	/** @return string changed XML */
	public function xml(): string {
		$xml = $this->dom->saveXML();
		if ($xml === false || strlen($xml) > OfficeLimits::MAX_PART_BYTES) { throw new ToolFailure(Translator::t('Edited DOCX part exceeds the size limit.')); }
		DocxPreflight::inspect($xml);
		DocxPreflight::verifyText($xml, $this->text);
		return $xml;
	}
	/** @param int $start byte offset @param int $length byte length @return list<array{index:int,start:int,end:int,group:int,safe:bool}> intersecting spans */
	private function cover(int $start, int $length): array {
		return array_values(array_filter($this->spans, static fn (array $s): bool => $s['end'] > $start && $s['start'] < $start + $length));
	}
	/** @param DOMNode $node subtree @param bool $safe whether every enclosing element is supported @return void */
	private function walk(DOMNode $node, bool $safe): void {
		if ($node instanceof DOMElement) {
			$name = $node->localName;
			$word = $node->namespaceURI === self::W;
			if ($word && in_array($name, ['proofErr', 'bookmarkStart', 'bookmarkEnd', 'permStart', 'permEnd', 'lastRenderedPageBreak'], true)) { return; }
			if ($word && in_array($name, ['br', 'cr', 'tab'], true)) { $this->text .= "\n"; $this->group++; return; }
			if ($word && $name === 'p') { $this->group++; }
			if ($word && $name === 'fldChar') {
				$this->group++;
				$this->fields += $node->getAttributeNS(self::W, 'fldCharType') === 'end' ? -1 : ($node->getAttributeNS(self::W, 'fldCharType') === 'begin' ? 1 : 0);
			}
			if ($word && str_starts_with($name, 'comment')) {
				$this->group++;
				$this->comments += $name === 'commentRangeStart' ? 1 : ($name === 'commentRangeEnd' ? -1 : 0);
			}
			if ($word && $name === 't') {
				$value = $node->textContent;
				$start = strlen($this->text);
				if (strlen($value) > OfficeLimits::MAX_PART_BYTES - $start) { throw new ToolFailure(Translator::t('DOCX text exceeds the size limit.')); }
				$this->text .= $value;
				$this->spans[] = ['index' => $this->nodeIndex++, 'start' => $start, 'end' => strlen($this->text), 'group' => $this->group, 'safe' => $safe && $this->fields === 0 && $this->comments === 0];
				return;
			}
			if ($word && in_array($name, ['rPr', 'pPr', 'tblPr', 'trPr', 'tcPr', 'sectPr'], true)) { return; }
			$allowed = $word && in_array($name, ['document', 'body', 'hdr', 'ftr', 'p', 'r', 'tbl', 'tr', 'tc', 'tblGrid', 'gridCol'], true);
			if (!$allowed) { $this->group++; $safe = false; }
		}
		foreach ($node->childNodes as $child) { $this->walk($child, $safe); }
		if ($node instanceof DOMElement) {
			if (in_array($node->localName, ['p', 'tc'], true)) { $this->text .= "\n"; $this->group++; }
			elseif (!$safe) { $this->group++; }
		}
	}
}
