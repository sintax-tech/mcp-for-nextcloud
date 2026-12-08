<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\NextcloudApi\Talk;

use RuntimeException;

/**
 * Text-level readers of Talk source files for generate-talk-file-rooms.php: they only match source text, never load or
 * execute it, and throw as soon as an expected shape is missing, so a changed release stops the generator instead of
 * recording a partial contract.
 */
final class TalkSourceShapes {
	/** Not instantiable: static readers only. */
	private function __construct() {
	}

	/**
	 * Throws unless the expected shape was found.
	 *
	 * @param bool $found whether the shape matched
	 * @param string $what the shape, for the message
	 * @return void
	 * @throws RuntimeException when the shape is missing
	 */
	public static function must(bool $found, string $what): void {
		if (!$found) {
			throw new RuntimeException('Unknown Talk source shape: ' . $what);
		}
	}

	/**
	 * Whether a pattern matches, throwing on a missing match.
	 *
	 * @param string $pattern PCRE pattern
	 * @param string $source source to search
	 * @param string $what the shape, for the message
	 * @return array<int|string, string> the match groups
	 * @throws RuntimeException when the pattern does not match
	 */
	public static function match(string $pattern, string $source, string $what): array {
		self::must(preg_match($pattern, $source, $match) === 1, $what);
		return $match;
	}

	/**
	 * The source of one method, from its signature to the closing brace at class indentation.
	 *
	 * @param string $source PHP source of the class
	 * @param string $name method name
	 * @return string the method source
	 * @throws RuntimeException when the method is missing
	 */
	public static function method(string $source, string $name): string {
		return self::match('/\n\t(?:public|protected|private) function ' . $name . '\(.*?\n\t}\n/s', $source, $name . '()')[0];
	}

	/**
	 * The parameter list of one method, with the whitespace collapsed.
	 *
	 * @param string $source PHP source of the class
	 * @param string $name method name
	 * @return string the parameters, such as "string $fileId, string $userId"
	 * @throws RuntimeException when the method is missing
	 */
	public static function parameters(string $source, string $name): string {
		$match = self::match('/\n\t(?:public|protected|private) function ' . $name . '\(([^)]*)\)/', $source, $name . '() parameters');
		return trim((string)preg_replace('/\s+/', ' ', rtrim(trim($match[1]), ',')));
	}

	/**
	 * The value of one constant of a class source, as an int or a string.
	 *
	 * @param string $source PHP source of the class
	 * @param string $name constant name
	 * @return int|string the value
	 * @throws RuntimeException when the constant is missing
	 */
	public static function constant(string $source, string $name): int|string {
		$match = self::match('/public const (?:\w+ )?' . $name . " = (?:(\\d+)|'([^']*)');/", $source, 'const ' . $name);
		return ($match[2] ?? '') !== '' ? $match[2] : (int)$match[1];
	}

	/**
	 * The names of the given steps, which must all appear in a source in that order.
	 *
	 * @param string $source source to search
	 * @param array<string, string> $steps step name => exact source fragment
	 * @return list<string> the step names, in source order
	 * @throws RuntimeException when a step is missing or out of order
	 */
	public static function order(string $source, array $steps): array {
		$at = -1;
		foreach ($steps as $step => $needle) {
			$position = strpos($source, $needle);
			self::must($position !== false && $position > $at, 'step ' . $step);
			$at = $position;
		}
		return array_keys($steps);
	}

	/**
	 * The listener aliases Application registers for each event, in registration order.
	 *
	 * @param string $application source of AppInfo/Application.php
	 * @return array<string, list<string>> event short name => listener aliases
	 */
	public static function registrations(string $application): array {
		preg_match_all('/registerEventListener\((\w+)::class, (\w+)::class\);/', $application, $found, PREG_SET_ORDER);
		$registrations = [];
		foreach ($found as [, $event, $listener]) {
			$registrations[$event][] = $listener;
		}
		return $registrations;
	}

	/**
	 * The handler method each event reaches in the `match ($event::class)` of one method, grouped arms included.
	 *
	 * @param string $method source of the method holding the match
	 * @return array<string, string> event short name => handler method name
	 */
	public static function matchArms(string $method): array {
		preg_match_all('/((?:\w+::class,\s*)*\w+::class)\s*=>\s*\$this->(\w+)\(/', $method, $arms, PREG_SET_ORDER);
		$handlers = [];
		foreach ($arms as [, $events, $handler]) {
			preg_match_all('/(\w+)::class/', $events, $names);
			foreach ($names[1] as $event) {
				$handlers[$event] = $handler;
			}
		}
		return $handlers;
	}
}
