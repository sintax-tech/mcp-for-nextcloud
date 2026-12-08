<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\NextcloudApi;

use UnexpectedValueException;

/**
 * PHP source of an app release reduced to its tokens, so a recorded shape compares code and not its layout: whitespace
 * and comments are dropped and every other token is joined by one space. Brackets are matched on the token list, so a
 * bracket inside a string never counts. The text is only tokenized, never run.
 */
final class PhpCanon {
	/** Modifiers that may precede `function` in a method declaration. */
	private const MODIFIERS = ['public', 'protected', 'private', 'static', 'final', 'abstract'];

	/** Static helpers only. */
	private function __construct() {
	}

	/**
	 * @param string $code PHP code, with or without its opening tag
	 * @return string its tokens without whitespace and comments, joined by one space
	 */
	public static function of(string $code): string {
		return implode(' ', self::tokens($code));
	}

	/**
	 * One method of a class, from its modifiers to its closing brace, in canonical form.
	 *
	 * @param string $source the class file
	 * @param string $name the method
	 * @return string the canonical method
	 * @throws UnexpectedValueException when the method is absent, declared more than once or has no body
	 */
	public static function method(string $source, string $name): string {
		$tokens = self::tokens($source);
		$starts = [];
		foreach ($tokens as $i => $token) {
			if ($token === 'function' && ($tokens[$i + 1] ?? null) === $name && ($tokens[$i + 2] ?? null) === '(') {
				$starts[] = $i;
			}
		}
		if (count($starts) !== 1) {
			throw new UnexpectedValueException("method $name: not declared exactly once");
		}
		$start = $starts[0];
		while ($start > 0 && in_array($tokens[$start - 1], self::MODIFIERS, true)) {
			$start--;
		}
		$open = $starts[0] + 2;
		while (isset($tokens[$open]) && $tokens[$open] !== '{' && $tokens[$open] !== ';') {
			$open = $tokens[$open] === '(' ? self::closing($tokens, $open) + 1 : $open + 1;
		}
		if (($tokens[$open] ?? ';') !== '{') {
			throw new UnexpectedValueException("method $name: no body");
		}
		return implode(' ', array_slice($tokens, $start, self::closing($tokens, $open) - $start + 1));
	}

	/**
	 * The statements of a method body in order, nested ones included, each with the blocks that enclose it: the body is
	 * cut at every `;`, `{` and `}`, the text before a `{` is the head of a block (a condition, `try`, `else`...) and is
	 * itself a statement, and every statement carries the heads of the blocks it is inside, outermost first. A statement
	 * moved into another block, or wrapped by one more, therefore reads differently.
	 *
	 * @param string $method a canonical method from {@see self::method()}
	 * @return list<array{0: list<string>, 1: string}> each statement as [the enclosing block heads, its canonical text]
	 */
	public static function fragments(string $method): array {
		$tokens = explode(' ', $method);
		$fragments = [];
		$blocks = [];
		$current = [];
		foreach (array_slice($tokens, (int)array_search('{', $tokens, true) + 1) as $token) {
			if (!in_array($token, [';', '{', '}'], true)) {
				$current[] = $token;
				continue;
			}
			$text = implode(' ', $current);
			if ($current !== [] || $token === '{') {
				$fragments[] = [$blocks, $text];
			}
			$current = [];
			if ($token === '{') {
				$blocks[] = $text;
			} elseif ($token === '}') {
				array_pop($blocks);
			}
		}
		return $fragments;
	}

	/**
	 * The top-level arguments of the one call whose tokens start with $call, such as `new IMAPMessage`.
	 *
	 * @param string $code PHP code or canonical code
	 * @param string $call canonical start of the call, without its parenthesis
	 * @return list<string> the arguments, canonical
	 * @throws UnexpectedValueException when the call is absent or occurs more than once
	 */
	public static function arguments(string $code, string $call): array {
		$tokens = self::tokens($code);
		$head = [...explode(' ', $call), '('];
		$found = [];
		foreach (array_keys($tokens) as $i) {
			if (array_slice($tokens, $i, count($head)) === $head) {
				$found[] = $i + count($head) - 1;
			}
		}
		if (count($found) !== 1) {
			throw new UnexpectedValueException("call $call: not exactly once");
		}
		$arguments = [];
		$current = [];
		$close = self::closing($tokens, $found[0]);
		for ($i = $found[0] + 1; $i < $close; $i++) {
			if ($tokens[$i] === ',' && $current !== []) {
				$arguments[] = implode(' ', $current);
				$current = [];
				continue;
			}
			$end = in_array($tokens[$i], ['(', '[', '{'], true) ? self::closing($tokens, $i) : $i;
			array_push($current, ...array_slice($tokens, $i, $end - $i + 1));
			$i = $end;
		}
		if ($current !== []) {
			$arguments[] = implode(' ', $current);
		}
		return $arguments;
	}

	/**
	 * @param string $code PHP code, with or without its opening tag
	 * @return list<string> its tokens without whitespace and comments
	 */
	private static function tokens(string $code): array {
		$tokens = [];
		foreach (token_get_all(str_starts_with(ltrim($code), '<?php') ? $code : '<?php ' . $code) as $token) {
			if (is_array($token) && in_array($token[0], [T_OPEN_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
				continue;
			}
			$tokens[] = is_array($token) ? $token[1] : $token;
		}
		return $tokens;
	}

	/**
	 * @param list<string> $tokens the tokens
	 * @param int $open index of an opening bracket
	 * @return int index of the bracket that closes it
	 * @throws UnexpectedValueException when it is never closed
	 */
	private static function closing(array $tokens, int $open): int {
		$depth = 0;
		foreach (array_slice($tokens, $open, null, true) as $i => $token) {
			// Inside a string, `{$x}` tokenizes as `{` and `${x}` as `${`; both close with `}`.
			$depth += in_array($token, ['(', '[', '{', '${'], true) ? 1 : (in_array($token, [')', ']', '}'], true) ? -1 : 0);
			if ($depth === 0) {
				return $i;
			}
		}
		throw new UnexpectedValueException('unbalanced brackets');
	}
}
