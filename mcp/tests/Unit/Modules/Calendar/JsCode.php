<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use RuntimeException;

/**
 * A shape reader for the JavaScript sources pinned by SHA-256 in calendar-recurrence-native/sources.json, without a
 * JavaScript parser or runtime. The identity of those sources is guaranteed by their hash; this reader only locates
 * the cited steps inside them. It recognizes comments (block, and // with or without whitespace before it), single
 * and double-quoted strings, templates without nested interpolation, and regular expressions in a common expression
 * position (after one of `(,=:[!&|?{};` or `return`). It does NOT handle a regular expression after `)` (such as
 * right after an `if (...)` header) nor templates nested inside `${...}`; text there is read as if it were code.
 * It is not a general classifier of executable code and proves no reachability: a step counts when it starts
 * outside the recognized comments and literals, inside the method or branch the contract cites.
 */
final class JsCode {
	/** Mask byte of code. */
	private const CODE = 'c';
	/** Mask byte of a literal. */
	private const LITERAL = 'l';
	/** Characters after which a slash starts a regular-expression literal instead of a division. */
	private const REGEX_PREFIX = '(,=:[!&|?{};';

	/**
	 * @param string $code source without comments
	 * @param string $mask one byte per byte of $code: CODE or LITERAL
	 */
	private function __construct(private string $code, private string $mask) {
	}

	/**
	 * @param string $source JavaScript source
	 * @return self the source without comments, with its literals marked
	 * @throws RuntimeException when a comment or literal is left open
	 */
	public static function fromSource(string $source): self {
		$code = '';
		$mask = '';
		$length = strlen($source);
		for ($i = 0; $i < $length;) {
			$char = $source[$i];
			$next = $source[$i + 1] ?? '';
			if ($char === '/' && $next === '/') {
				$end = strpos($source, "\n", $i);
				$i = $end === false ? $length : $end;
			} elseif ($char === '/' && $next === '*') {
				$end = strpos($source, '*/', $i + 2) ?: throw new RuntimeException('Unclosed block comment');
				$i = $end + 2;
			} elseif ($char === "'" || $char === '"' || $char === '`' || ($char === '/' && self::startsRegex($code))) {
				$end = self::literalEnd($source, $i);
				$code .= substr($source, $i, $end - $i);
				$mask .= str_repeat(self::LITERAL, $end - $i);
				$i = $end;
			} else {
				$code .= $char;
				$mask .= self::CODE;
				$i++;
			}
		}
		return new self($code, $mask);
	}

	/**
	 * @param string $opener pattern ending with the block's opening brace; the first match that starts in code is used
	 * @return self the code between that brace and its matching closing brace
	 * @throws RuntimeException when the opener is missing or the block is unbalanced
	 */
	public function block(string $opener): self {
		preg_match_all($opener, $this->code, $matches, PREG_OFFSET_CAPTURE);
		foreach ($matches[0] as [$text, $offset]) {
			if ($this->mask[$offset] !== self::CODE) {
				continue;
			}
			$start = $offset + strlen($text);
			$depth = 1;
			for ($i = $start, $length = strlen($this->code); $i < $length; $i++) {
				if ($this->mask[$i] === self::CODE) {
					$depth += $this->code[$i] === '{' ? 1 : ($this->code[$i] === '}' ? -1 : 0);
				}
				if ($depth === 0) {
					return new self(substr($this->code, $start, $i - $start), substr($this->mask, $start, $i - $start));
				}
			}
			throw new RuntimeException('Unbalanced block: ' . $opener);
		}
		throw new RuntimeException('Missing block: ' . $opener);
	}

	/**
	 * @param string $needle text to find
	 * @param int $offset byte offset to search from
	 * @return int|null position of the first occurrence that starts in code
	 */
	public function find(string $needle, int $offset = 0): ?int {
		while (($position = strpos($this->code, $needle, $offset)) !== false) {
			if ($this->mask[$position] === self::CODE) {
				return $position;
			}
			$offset = $position + 1;
		}
		return null;
	}

	/**
	 * @param string $needle text to find
	 * @return bool whether it occurs starting in code
	 */
	public function has(string $needle): bool {
		return $this->find($needle) !== null;
	}

	/**
	 * @param string $code code emitted so far
	 * @return bool whether a slash at this point opens a regular-expression literal
	 */
	private static function startsRegex(string $code): bool {
		$before = rtrim($code);
		return $before === '' || str_contains(self::REGEX_PREFIX, $before[-1]) || str_ends_with($before, 'return');
	}

	/**
	 * @param string $source JavaScript source
	 * @param int $start offset of the opening quote, backtick or slash
	 * @return int offset just after the closing delimiter
	 * @throws RuntimeException when the literal is not closed
	 */
	private static function literalEnd(string $source, int $start): int {
		$quote = $source[$start];
		$class = false;
		for ($i = $start + 1, $length = strlen($source); $i < $length; $i++) {
			$char = $source[$i];
			if ($char === '\\') {
				$i++;
			} elseif ($quote === '/' && ($char === '[' || ($char === ']' && $class))) {
				$class = $char === '[';
			} elseif ($char === $quote && !$class) {
				return $i + 1;
			} elseif ($char === "\n" && $quote !== '`') {
				break;
			}
		}
		throw new RuntimeException('Unclosed literal at byte ' . $start);
	}
}
