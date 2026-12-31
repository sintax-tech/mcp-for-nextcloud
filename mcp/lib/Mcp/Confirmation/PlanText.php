<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Confirmation;

use OCA\Mcp\Platform\Text\VisibleText;

/**
 * The single rule that makes text written by somebody else inert inside a confirmation plan.
 *
 * Titles, notes, names and messages come from the model, from the person and from other accounts, so none of
 * them may be read as Markdown or HTML, nor open a new line of the plan: a forged heading or footer would
 * pass for text the server wrote. Every renderer builds its lines with these helpers and never with a raw
 * value. The card renders from the same inputs with a scoped display rule for quoted values.
 */
final class PlanText {
	/** Default cut for one inline value. */
	public const INLINE_MAX = 200;
	/** Characters the Markdown inline syntax gives a meaning to, and the HTML and entity openers. */
	private const SPECIAL = ['\\', '`', '*', '_', '[', ']', '<', '>', '#', '|', '~', '&'];
	/** Marks a list item of the plan while a card is rendered; {@see PlanCard} takes it out again and never shows it. */
	public const ITEM = "\x02";
	/** Marks a line of the card with a value that is not shown exactly; {@see PlanCard} takes it out again and never shows it. */
	public const INEXACT = "\x03";
	private static bool $renderingCard = false;

	/** @param \Closure(): string $render renders the body from the original plan data */
	public static function forCard(\Closure $render): string {
		$previous = self::$renderingCard;
		self::$renderingCard = true;
		try {
			return $render();
		} finally {
			self::$renderingCard = $previous;
		}
	}

	/** @return bool whether the body is being rendered for the card, whose lines are short; the chat text needs no such cut */
	public static function onCard(): bool {
		return self::$renderingCard;
	}

	/**
	 * A line that names one of the things the person approves, such as a file of a list. The text is the same everywhere;
	 * the card only learns that it may not be approved from there once this line is cut.
	 *
	 * @param string $line inert Markdown, without its bullet
	 * @return string the line to put after the bullet
	 */
	public static function item(string $line): string {
		return (self::$renderingCard ? self::ITEM : '') . $line;
	}

	/**
	 * A value the card had to cut or flatten. The plan may then not be approved from the card, since the exact value is only in the chat.
	 *
	 * @param string $inert the inert Markdown shown instead of the exact value
	 * @return string the same, marked for the card; outside the card it is returned as it is
	 */
	public static function inexact(string $inert): string {
		return (self::$renderingCard ? self::INEXACT : '') . $inert;
	}

	/**
	 * @param string $text user, model or third-party text
	 * @return bool whether one line of plain text shows it exactly: no line break, tab, repeated or outer space, nor hidden character
	 */
	public static function isPlain(string $text): bool {
		return preg_match('/ {2,}|\A | \z|(?! )\p{Zs}|\A\x{FEFF}/u', $text) === 0 && VisibleText::markControls($text) === $text;
	}

	/**
	 * One line of plain text, not escaped: for strings that travel as data and are escaped once, when a plan is rendered.
	 *
	 * @param string $text user, model or third-party text
	 * @param int $max characters kept; longer text ends with an ellipsis
	 * @return string the text on one line, without control characters
	 */
	public static function flat(string $text, int $max = self::INLINE_MAX): string {
		$clean = self::collapse($text);
		return mb_strlen($clean) > $max ? rtrim(mb_substr($clean, 0, $max)) . '…' : $clean;
	}

	/**
	 * A value the model must repeat exactly, using inline code when possible.
	 *
	 * @param string $text value to show
	 * @return string reversible, inert Markdown, or an empty string for an empty value
	 */
	public static function code(string $text): string {
		return self::identifier($text, code: true);
	}

	/**
	 * @param string $text reusable identifier, such as a path, tag or ETag
	 * @param bool $code keep the established inline-code form for confirmation arguments
	 * @return string reversible Markdown without marking, collapsing or cutting the value
	 */
	public static function identifier(string $text, bool $code = false): string {
		if (!self::isPlain($text)) {
			return self::quoted($text, preserveShaping: true);
		}
		$backtick = chr(96);
		if ($code && $text !== '' && trim($text, ' ') === $text && !str_contains($text, $backtick)) {
			return $backtick . $text . $backtick;
		}
		return self::escape(mb_scrub($text, 'UTF-8'));
	}

	/** @return string reusable identifier in bold, or an empty string */
	public static function strongIdentifier(string $text): string {
		return $text === '' ? '' : '**' . self::identifier($text) . '**';
	}

	/**
	 * One line of inert text: no line break survives, nothing is read as Markdown, HTML or a link.
	 *
	 * @param string $text user, model or third-party text
	 * @param int $max characters kept before escaping; longer text ends with an ellipsis
	 * @return string text safe to put inside a line of the plan
	 */
	public static function inline(string $text, int $max = self::INLINE_MAX): string {
		$clean = self::collapse(VisibleText::markControls(str_replace(["\r\n", "\r", "\n", "\t"], ' ', $text)));
		$cut = mb_strlen($clean) > $max;
		return self::escape($cut ? rtrim(mb_substr($clean, 0, $max)) : $clean) . ($cut ? '…' : '');
	}

	/**
	 * A complete JSON string made inert as Markdown, with ambiguous whitespace and format characters visible.
	 *
	 * Quotes and backslashes distinguish a name from its delimiters; repeated spaces, Unicode separators,
	 * format characters and controls use JSON escapes so a renderer cannot hide them. Ordinary single spaces
	 * stay readable. No text is collapsed or cut. Valid UTF-8 remains reversible after removing the Markdown
	 * escaping and decoding JSON. During card rendering, hidden controls are marked directly in the original value.
	 *
	 * @param string $text name to show exactly; invalid UTF-8 is replaced as in the other text helpers
	 * @param bool $preserveShaping retain joiners and soft hyphens in reusable identifiers
	 * @return string quoted text safe to put inside a line of the plan
	 */
	public static function quoted(string $text, bool $preserveShaping = false): string {
		if (self::$renderingCard && VisibleText::markControls($text, multiline: true, preserveLineEndings: true) !== $text) {
			return '"' . self::escape(VisibleText::markControls($text)) . '"';
		}
		$json = json_encode($text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
		if ($preserveShaping) {
			$json = VisibleText::escapeJson($json);
		}
		$pattern = $preserveShaping
			? '/ {2,}|(?<=\A") +| +(?="\z)|(?! )[\p{Zs}\x{FEFF}]/u'
			: '/ {2,}|(?! )[\p{Z}\p{Cf}\p{Cc}]/u';
		$visible = preg_replace_callback(
			$pattern,
			static function (array $match): string {
				if ($match[0][0] === ' ') {
					return str_repeat('\\u0020', strlen($match[0]));
				}
				$escaped = '';
				foreach (unpack('n*', mb_convert_encoding($match[0], 'UTF-16BE', 'UTF-8')) as $unit) {
					$escaped .= sprintf('\\u%04x', $unit);
				}
				return $escaped;
			},
			$json
		);

		return self::escape($visible ?? $json);
	}

	/**
	 * @param string $text user, model or third-party text
	 * @param int $max characters kept before escaping
	 * @return string the text in bold, or an empty string when nothing is left of it
	 */
	public static function strong(string $text, int $max = self::INLINE_MAX): string {
		$inline = self::inline($text, $max);
		return $inline === '' ? '' : '**' . $inline . '**';
	}

	/**
	 * @param string $text user, model or third-party text
	 * @param int $max characters kept before escaping
	 * @return string the text in italics, or an empty string when nothing is left of it
	 */
	public static function em(string $text, int $max = self::INLINE_MAX): string {
		$inline = self::inline($text, $max);
		return $inline === '' ? '' : '*' . $inline . '*';
	}

	/**
	 * A block quote that keeps the line breaks of the text but lets no line leave the block.
	 *
	 * @param string $text message or paragraph typed by somebody else
	 * @param int $max characters kept before escaping; longer text ends with an ellipsis
	 * @return string quoted lines, or an empty string when there is no text
	 */
	public static function quote(string $text, int $max = self::INLINE_MAX): string {
		$text = trim(VisibleText::markControls($text, multiline: true));
		if ($text === '') {
			return '';
		}
		$cut = mb_strlen($text) > $max;
		if ($cut) {
			$text = mb_substr($text, 0, $max);
		}
		$lines = [];
		foreach (explode("\n", $text) as $line) {
			$line = self::collapse($line);
			$lines[] = rtrim('> ' . self::escape($line));
		}
		if ($cut) {
			$lines[count($lines) - 1] .= '…';
		}
		return implode("\n", $lines);
	}

	/**
	 * @param string $text any text, possibly with invalid UTF-8
	 * @return string the text on one line: every run of line breaks, tabs, spaces and control characters is one space
	 */
	private static function collapse(string $text): string {
		return trim(preg_replace('/[\p{Cc}\p{Zl}\p{Zp}\s]+/u', ' ', mb_scrub($text, 'UTF-8')) ?? '');
	}

	/**
	 * @param string $line single line, already free of control characters
	 * @return string the line with Markdown characters, bare URLs and a leading list marker neutralized
	 */
	private static function escape(string $line): string {
		$out = '';
		foreach (mb_str_split($line) as $char) {
			$out .= in_array($char, self::SPECIAL, true) ? '\\' . $char : $char;
		}
		// "(" matters only right after "]", where it would open a link target; elsewhere "(pedro)" reads better as it is.
		$out = str_replace('\\](', '\\]\\(', $out);
		// A bare address becomes a link in most renderers: break the scheme separator and the www form.
		$out = preg_replace('#:(?=//)#', '\\:', $out) ?? $out;
		$out = preg_replace('/\b(www)\./i', '$1\\.', $out) ?? $out;
		// Only the start of a line can open a list: "- x", "+ x", "1. x", "1) x".
		return self::escapeLeadingMarker($out);
	}

	/**
	 * @param string $line escaped line
	 * @return string line whose leading list marker, if any, is backslash-escaped
	 */
	private static function escapeLeadingMarker(string $line): string {
		if (preg_match('/^([-+])(?= )/', $line) === 1) {
			return '\\' . $line;
		}
		return preg_replace('/^(\d{1,9})([.)])(?= )/', '$1\\\\$2', $line, 1) ?? $line;
	}
}
