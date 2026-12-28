<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Importing;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/**
 * The text of exactly one vCard, checked line by line before any parser sees it.
 *
 * The parser stops at the first card, forgives a missing end and skips the parts of a line it does not understand, so a
 * damaged card would be stored without the person knowing. Here every line has to be a whole property. The text itself is
 * kept as it was sent; only the line breaks are normalized.
 */
final class VCardText {
	/** Properties whose content is a file, which has to be inside the card. */
	private const FILES = ['PHOTO', 'LOGO', 'SOUND', 'KEY'];
	/** One whole property: optional group, name, parameters and the colon before its value. */
	private const PROPERTY = '/^(?:[A-Z0-9-]+\.)?(?<name>[A-Z0-9-]+)(?<parameters>(?:;[A-Z0-9-]+(?:=(?:"[^"]+"|[^";:,]*+)(?:,(?:"[^"]+"|[^";:,]*+))*+)?+)*+):(?<value>.*)$/isD';

	/** @var list<string> lines of the card as sent, folding included, from BEGIN to END */
	private array $lines;
	/** @var list<array{name:string, parameters:string, value:string}> its properties, unfolded, with names in capitals */
	private array $properties = [];

	/**
	 * @param string $sent text of the call
	 * @throws ToolFailure when it is not exactly one card, or a line or an encoding is damaged
	 */
	public function __construct(string $sent) {
		// The native CardDAV answers are XML 1.0, which cannot carry most control characters nor U+FFFE and U+FFFF; surrogates are
		// no valid UTF-8. U+FFFD is what is left of a character that was already lost before the text arrived here.
		if (!mb_check_encoding($sent, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{FFFD}-\x{FFFF}]/u', $sent) !== 0) {
			throw self::refused(Translator::t('it has characters that were lost or are not allowed in a vCard'));
		}
		$text = str_replace(["\r\n", "\r"], "\n", trim(preg_replace('/\A\x{FEFF}/u', '', $sent) ?? $sent));
		$this->lines = array_values(array_filter(explode("\n", $text), static fn (string $line): bool => $line !== ''));
		$lines = self::unfolded($text);
		$cards = count(preg_grep('/^BEGIN:VCARD\s*$/iD', $lines) ?: []);
		if ($cards > 1) {
			throw self::refused(Translator::t('it has %s contacts; send exactly one', [(string)$cards]));
		}
		if (strtoupper((string)reset($lines)) !== 'BEGIN:VCARD' || strtoupper((string)end($lines)) !== 'END:VCARD') {
			throw self::refused(Translator::t('it must start with BEGIN:VCARD and end with END:VCARD'));
		}
		foreach (array_slice($lines, 1, -1, true) as $number => $line) {
			$this->properties[] = self::property($line, $number);
		}
	}

	/**
	 * @param string $name property name in capitals
	 * @return list<string> its values as sent, still escaped
	 */
	public function values(string $name): array {
		return array_column(array_filter($this->properties, static fn (array $property): bool => $property['name'] === $name), 'value');
	}

	/** @return int how many properties the card has */
	public function count(): int {
		return count($this->properties);
	}

	/**
	 * @param string $line whole property to add before the end of the card
	 * @return void
	 */
	public function add(string $line): void {
		array_splice($this->lines, -1, 0, [$line]);
		$this->properties[] = self::property($line, 0);
	}

	/** @return string the card with the line breaks vCard requires */
	public function text(): string {
		return implode("\r\n", $this->lines) . "\r\n";
	}

	/**
	 * @param string $reason what is wrong with the card, already translated
	 * @return ToolFailure the refusal that says it
	 */
	public static function refused(string $reason): ToolFailure {
		return new ToolFailure(Translator::t('The vCard was not imported: %s. Nothing was changed.', [$reason]));
	}

	/**
	 * Joins folded lines the way the parser does: a blank line ends a value.
	 *
	 * @param string $text card with single line feeds
	 * @return array<int, string> unfolded lines by the number of their first line, blank ones left out
	 */
	private static function unfolded(string $text): array {
		$lines = [];
		$open = null;
		foreach (explode("\n", $text) as $index => $line) {
			if ($line === '') {
				$open = null;
			} elseif ($open !== null && ($line[0] === ' ' || $line[0] === "\t")) {
				$lines[$open] .= substr($line, 1);
			} else {
				$open = $index + 1;
				$lines[$open] = $line;
			}
		}
		return $lines;
	}

	/**
	 * @param string $line unfolded line
	 * @param int $number its number in the text of the call
	 * @return array{name:string, parameters:string, value:string} the property on it
	 * @throws ToolFailure when the line is not one whole property or its file or character set cannot be read
	 */
	private static function property(string $line, int $number): array {
		if (preg_match(self::PROPERTY, $line, $parts) !== 1 || in_array(strtoupper($parts['name']), ['BEGIN', 'END'], true)) {
			throw self::refused(Translator::t('line %s is damaged or incomplete', [(string)$number]));
		}
		$parameters = strtoupper($parts['parameters']);
		$base64 = preg_match('/;ENCODING="?(?:B|BASE64)"?(?=;|$)/D', $parameters) === 1 ? $parts['value']
			: (preg_match('/^data:[^,]*;base64,(.*)$/isD', str_replace('\\', '', $parts['value']), $data) === 1 ? $data[1] : '');
		if (base64_decode($base64, true) === false || preg_match('/;CHARSET=(?!"?UTF-8"?(?:;|$))/D', $parameters) === 1) {
			throw self::refused(Translator::t('the encoding of line %s is broken', [(string)$number]));
		}
		if (in_array(strtoupper($parts['name']), self::FILES, true) && self::external(strtoupper($parts['name']), $parameters, $parts['value'])) {
			throw self::refused(Translator::t('line %s points to a file outside the vCard; photos, logos, sounds and keys must be embedded in it', [(string)$number]));
		}
		return ['name' => strtoupper($parts['name']), 'parameters' => $parameters, 'value' => $parts['value']];
	}

	/**
	 * Tells an address the server or a client would fetch from content that is in the card.
	 *
	 * @param string $name one of {@see self::FILES}
	 * @param string $parameters its parameters, in capitals
	 * @param string $value its value as sent
	 * @return bool whether the content is somewhere else; a key may also be plain text
	 */
	private static function external(string $name, string $parameters, string $value): bool {
		$value = trim(str_replace('\\', '', $value));
		if ($value === '' || stripos($value, 'data:') === 0 || preg_match('/;ENCODING="?(?:B|BASE64)"?(?=;|$)/D', $parameters) === 1) {
			return false;
		}
		return $name !== 'KEY' || preg_match('/;VALUE="?URI"?(?=;|$)/D', $parameters) === 1 || preg_match('/^[a-z][a-z0-9+.-]*:/i', $value) === 1;
	}
}
