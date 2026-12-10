<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\News\Presentation;

use DOMDocument;
use DOMElement;
use DOMNode;

/** Extracts visible text from a bounded HTML fragment without resolving external resources. */
final class NewsHtml {
	private const TAG_END = '(?:[^>"\x27]++|"[^"]*"|\x27[^\x27]*\x27)*+>';
	private const RAW = ['script', 'style', 'title', 'iframe', 'xmp', 'noembed', 'noframes', 'noscript'];
	private const HIDDEN = ['script', 'style', 'head', 'title', 'iframe', 'template', 'svg', 'math', 'object', 'canvas', 'textarea'];
	private const BLOCK = ['p', 'div', 'li', 'ul', 'ol', 'tr', 'table', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
		'blockquote', 'pre', 'section', 'article', 'header', 'footer', 'dt', 'dd', 'figcaption', 'figure'];

	private function __construct() {
	}

	/** @param string $html Bounded, valid UTF-8 input. @return string Visible text with block breaks. */
	public static function text(string $html): string {
		$document = new DOMDocument();
		$fragment = self::withoutRawMarkup($html);
		$prefix = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>';
		if (!$document->loadHTML($prefix . $fragment, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
			return '';
		}
		$text = '';
		self::appendText($document, $text);
		$text = preg_replace('/[ \t\x{00A0}]+/u', ' ', $text) ?? '';
		$text = preg_replace('/ *\n */', "\n", $text) ?? '';
		return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? '');
	}

	/**
	 * Removes constructs that the legacy HTML parser may turn into visible text during error recovery.
	 * Consume complete tags including quoted attributes before looking for the next markup opener.
	 *
	 * @param string $html Bounded HTML.
	 * @return string HTML with raw elements, comments and CDATA removed.
	 */
	private static function withoutRawMarkup(string $html): string {
		$out = '';
		$offset = 0;
		$inHead = false;
		while (($open = strpos($html, '<', $offset)) !== false) {
			if (!$inHead) {
				$out .= substr($html, $offset, $open - $offset);
			}
			if (substr_compare($html, '<![CDATA[', $open, 9, true) === 0) {
				$end = strpos($html, ']]>', $open + 9);
				if ($end === false) {
					return $out;
				}
				$offset = $end + 3;
				continue;
			}
			if (substr_compare($html, '<!--', $open, 4) === 0) {
				if (preg_match('/--!?>/', $html, $end, PREG_OFFSET_CAPTURE, $open + 4) !== 1) {
					return $out;
				}
				$offset = $end[0][1] + strlen($end[0][0]);
				continue;
			}
			if (preg_match('~\G<(/?)([a-z][^\s/>]*)(?=[\s/>])~i', $html, $start, 0, $open) !== 1) {
				if (!$inHead) {
					$out .= '<';
				}
				$offset = $open + 1;
				continue;
			}
			if (preg_match('~\G' . self::TAG_END . '~', $html, $tail, 0, $open + strlen($start[0])) !== 1) {
				return $out;
			}
			$offset = $open + strlen($start[0]) + strlen($tail[0]);
			$name = strtolower($start[2]);
			if ($name === 'head') {
				$inHead = $start[1] === '';
				continue;
			}
			if ($start[1] === '' && in_array($name, self::RAW, true)) {
				$close = '~</' . $name . '(?=[\s/>])' . self::TAG_END . '~i';
				if (preg_match($close, $html, $end, PREG_OFFSET_CAPTURE, $offset) !== 1) {
					return $out;
				}
				$offset = $end[0][1] + strlen($end[0][0]);
				continue;
			}
			if (!$inHead) {
				$out .= $start[0] . $tail[0];
			}
		}
		return $inHead ? $out : $out . substr($html, $offset);
	}

	/** @param DOMNode $node Current parsed node. @param string $out Accumulated visible text. */
	private static function appendText(DOMNode $node, string &$out): void {
		if ($node->nodeType === XML_TEXT_NODE) {
			$out .= $node->nodeValue;
			return;
		}
		$name = $node instanceof DOMElement ? strtolower($node->tagName) : '';
		if (in_array($name, self::HIDDEN, true)) {
			return;
		}
		if ($name === 'br' || $name === 'hr') {
			$out .= "\n";
			return;
		}
		$block = in_array($name, self::BLOCK, true);
		if ($block) {
			$out .= "\n";
		}
		foreach ($node->childNodes as $child) {
			self::appendText($child, $out);
		}
		if ($block) {
			$out .= "\n";
		} elseif ($name === 'td' || $name === 'th') {
			$out .= "\t";
		}
	}
}
