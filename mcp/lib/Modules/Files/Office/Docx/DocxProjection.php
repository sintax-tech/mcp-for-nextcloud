<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Docx;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Office\OfficeRefusal;
use XMLReader;

/** The common streaming text projection used for both run selection and post-serialization verification. */
final class DocxProjection {
	private const W = DocxPreflight::WORD;
	private const VML = 'urn:schemas-microsoft-com:vml';
	private const SPECIAL_CONTAINERS = ['textbox', 'txbxContent', 'customXml', 'dir'];
	private const PROPERTIES = ['rPr', 'pPr', 'tblPr', 'trPr', 'tcPr', 'sectPr'];
	private const SEPARATORS = ['br', 'cr', 'tab', 'ptab'];
	private const CONTAINERS = ['document', 'body', 'hdr', 'ftr', 'p', 'r', 'tbl', 'tr', 'tc', 'tblGrid', 'gridCol',
		'proofErr', 'bookmarkStart', 'bookmarkEnd', 'permStart', 'permEnd', 'lastRenderedPageBreak'];
	private const TEXT = [XMLReader::TEXT, XMLReader::CDATA, XMLReader::SIGNIFICANT_WHITESPACE, XMLReader::WHITESPACE];

	private string $text = '';
	private int $units;
	/** @var list<array{index:int,start:int,end:int,reason:?string}> */
	private array $spans = [];
	/** @var array<int,string> protected boundary offsets */
	private array $boundaries = [];
	/** @var array<int,string> enclosing protected element names by depth */
	private array $protected = [];
	private int $fields = 0;
	private int $comments = 0;
	private int $ignoredDepth = -1;
	private int $index = 0;
	private ?int $start = null;

	/** @param bool $indexSpans whether to keep the search index or only the projected text */
	private function __construct(private bool $indexSpans) {}

	/** @param string $xml Word story @param bool $indexSpans whether to keep edit offsets @param int $unitLimit remaining package budget @return self admitted projection */
	public static function read(string $xml, bool $indexSpans = true, int $unitLimit = DocxPreflight::MAX_UNITS): self {
		$projection = new self($indexSpans);
		$projection->units = DocxPreflight::inspect($xml, true, $projection->consume(...), $unitLimit);
		return $projection;
	}

	/** @param XMLReader $reader current event @return void */
	private function consume(XMLReader $reader): void {
		$word = $reader->namespaceURI === self::W;
		$name = $reader->localName;
		$depth = $reader->depth;
		$type = $reader->nodeType;
		if ($this->ignoredDepth >= 0) {
			if ($word && $name === 't' && $type === XMLReader::ELEMENT) {
				$this->index++;
			}
			if ($depth === $this->ignoredDepth && $type === XMLReader::END_ELEMENT) {
				$this->ignoredDepth = -1;
			}
			return;
		}
		if ($this->start !== null) {
			if ($type === XMLReader::ELEMENT) {
				throw new OfficeRefusal(OfficeRefusal::MALFORMED, 'nested element in Word text');
			}
			if (in_array($type, self::TEXT, true)) {
				$this->text .= $reader->value;
			}
			if ($word && $name === 't' && $type === XMLReader::END_ELEMENT) {
				$this->finishText();
			}
			return;
		}
		if ($type === XMLReader::END_ELEMENT) {
			if ($word && ($name === 'p' || $name === 'tc')) {
				$this->text .= "\n";
			}
			if (isset($this->protected[$depth])) {
				$this->boundary($this->protected[$depth]);
				unset($this->protected[$depth]);
			}
		} elseif ($type === XMLReader::ELEMENT) {
			$this->element($reader, $word, $name);
		}
	}

	/** @param XMLReader $reader opening element @param bool $word in WordprocessingML @param string $name local name @return void */
	private function element(XMLReader $reader, bool $word, string $name): void {
		if ($word && (in_array($name, self::PROPERTIES, true) || $name === 'drawing')) {
			if ($name === 'drawing') {
				$this->boundary($name);
			}
			if (!$reader->isEmptyElement) {
				$this->ignoredDepth = $reader->depth;
			}
			return;
		}
		if ($word && $name === 't') {
			$this->start = strlen($this->text);
			if ($reader->isEmptyElement) {
				$this->finishText();
			}
			return;
		}
		if ($word && (in_array($name, self::SEPARATORS, true) || ($reader->isEmptyElement && ($name === 'p' || $name === 'tc')))) {
			$this->text .= "\n";
			return;
		}
		if ($word && $name === 'fldChar') {
			$this->fields = max(0, $this->fields + match ($reader->getAttributeNs('fldCharType', self::W)) {
				'begin' => 1, 'end' => -1, default => 0,
			});
			$this->boundary('field');
			return;
		}
		if ($word && in_array($name, ['commentRangeStart', 'commentRangeEnd', 'commentReference'], true)) {
			$this->comments = max(0, $this->comments + match ($name) {
				'commentRangeStart' => 1, 'commentRangeEnd' => -1, default => 0,
			});
			$this->boundary('comment');
			return;
		}
		if (!$word || !in_array($name, self::CONTAINERS, true)) {
			$reason = $word ? $name : ($name === 'textbox' && $reader->namespaceURI === self::VML ? 'textbox' : 'other');
			$this->boundary($reason);
			if (!$reader->isEmptyElement && $this->indexSpans) {
				$this->protected[$reader->depth] = $reason;
			}
		}
	}

	/** @param string $reason Word construct at this offset @return void */
	private function boundary(string $reason): void {
		if ($this->indexSpans) {
			$offset = strlen($this->text);
			if (!isset($this->boundaries[$offset]) || in_array($reason, self::SPECIAL_CONTAINERS, true)) {
				$this->boundaries[$offset] = $reason;
			}
		}
	}

	/** @return void Record a nonempty text span while keeping the DOM ordinal for empty nodes too. */
	private function finishText(): void {
		$end = strlen($this->text);
		if ($this->indexSpans && $end > $this->start) {
			$reason = $this->fields > 0 ? 'field' : ($this->comments > 0 ? 'comment' : $this->containerReason());
			$this->spans[] = ['index' => $this->index, 'start' => $this->start, 'end' => $end, 'reason' => $reason];
		}
		$this->index++;
		$this->start = null;
	}

	/** @return ?string a specific protected container inside a generic wrapper, or the outer container */
	private function containerReason(): ?string {
		$reason = null;
		foreach ($this->protected as $container) {
			if (in_array($container, self::SPECIAL_CONTAINERS, true)) {
				return $container;
			}
			$reason ??= $container;
		}
		return $reason;
	}

	/** @return int weighted units charged by the combined XML scan */
	public function units(): int { return $this->units; }

	/** @return string Text with Word line, tab, paragraph and table cell separators. */
	public function text(): string { return $this->text; }

	/** @param int $start first byte @param int $end exclusive end @return list<array{index:int,start:int,end:int,reason:?string}> affected spans */
	public function cover(int $start, int $end): array {
		return array_values(array_filter($this->spans, static fn (array $span): bool => $span['end'] > $start && $span['start'] < $end));
	}

	/** @param int $start first byte @param int $end exclusive end @return ?string reason for a protected occurrence */
	public function refusal(int $start, int $end): ?string {
		foreach ($this->cover($start, $end) as $span) {
			if ($span['reason'] !== null) {
				return self::reason($span['reason']);
			}
		}
		foreach ($this->boundaries as $offset => $reason) {
			if ($offset > $start && $offset < $end) {
				return self::reason($reason);
			}
		}
		return null;
	}

	/** @param string $kind protected Word construct @return string translated explanation */
	private static function reason(string $kind): string {
		return match ($kind) {
			'field', 'fldSimple', 'instrText' => Translator::t('The matching text touches a Word field boundary.'),
			'hyperlink' => Translator::t('The matching text touches a hyperlink boundary.'),
			'comment' => Translator::t('The matching text touches a comment boundary.'),
			'textbox', 'txbxContent' => Translator::t('The matching text touches a text box boundary.'),
			'customXml' => Translator::t('The matching text touches a custom XML boundary.'),
			'dir' => Translator::t('The matching text touches a text direction boundary.'),
			'sdt' => Translator::t('The matching text touches a content control boundary.'),
			'smartTag' => Translator::t('The matching text touches a smart tag boundary.'),
			'softHyphen' => Translator::t('The matching text crosses an optional hyphen boundary.'),
			'drawing' => Translator::t('The matching text crosses a drawing boundary.'),
			default => Translator::t('The matching text touches an unsupported Word markup boundary.'),
		};
	}

	/** @param string $xml serialized story @param string $expected expected complete projection @param int $unitLimit remaining budget @return void */
	public static function verify(string $xml, string $expected, int $unitLimit = DocxPreflight::MAX_UNITS): void {
		if (self::read($xml, false, $unitLimit)->text() !== $expected) {
			throw new ToolFailure(Translator::t('The edited DOCX text could not be verified. Nothing was written.'));
		}
	}
}
