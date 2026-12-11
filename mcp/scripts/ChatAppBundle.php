<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Scripts;

use RuntimeException;

/** Embeds a generated script and the view's Nextcloud translations in a standalone HTML document. */
final class ChatAppBundle {
	private const LOCALES = ['pt_BR' => 'pt-BR', 'es' => 'es', 'de' => 'de'];

	/**
	 * @param string $html view source
	 * @return list<string> English source strings declared in data-i18n attributes
	 */
	public static function keys(string $html): array {
		preg_match_all('/\bdata-i18n="([^"]+)"/u', $html, $matches);
		return array_values(array_unique(array_map(
			static fn (string $key): string => html_entity_decode($key, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
			$matches[1],
		)));
	}

	/**
	 * @param string $root app directory
	 * @param string $template HTML source path relative to src/
	 * @param string $script classic script composed by BundleText
	 * @return string complete HTML resource
	 * @throws RuntimeException when the source, markers or catalogs are invalid
	 */
	public static function render(string $root, string $template, string $script): string {
		if (!SourceCoverage::inside($root, $template)) {
			throw new RuntimeException("missing or escaping MCP App template: $template");
		}
		$html = file_get_contents($root . '/src/' . $template);
		if ($html === false || substr_count($html, '<!-- mcp:script -->') !== 1 || substr_count($html, '<!-- mcp:translations -->') !== 1) {
			throw new RuntimeException("invalid MCP App template: $template");
		}
		if (preg_match('~<[/!]?(?:script\b|--)~i', $script) === 1) {
			throw new RuntimeException("unsafe inline script in MCP App: $template");
		}
		$dictionary = self::translations($root, self::keys($html));
		return strtr($html, [
			'<!-- mcp:styles -->' => self::styles($root, $html),
			'<!-- mcp:script -->' => "\n" . $script,
			'<!-- mcp:translations -->' => json_encode($dictionary, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_UNESCAPED_UNICODE),
		]);
	}

	/**
	 * @param string $root app directory
	 * @param string $html view source
	 * @return string shared inline card styling when requested by the view
	 */
	private static function styles(string $root, string $html): string {
		if (!str_contains($html, '<!-- mcp:styles -->')) {
			return '';
		}
		$file = 'chat/card.css';
		if (!SourceCoverage::inside($root, $file)) {
			throw new RuntimeException("missing or escaping MCP App styles: $file");
		}
		$styles = file_get_contents($root . '/src/' . $file);
		if ($styles === false || preg_match('~</style~i', $styles) === 1) {
			throw new RuntimeException("invalid MCP App styles: $file");
		}
		return "\n" . $styles;
	}

	/**
	 * @param string $root app directory
	 * @param list<string> $keys English source strings for this view
	 * @return array<string, array<string, string>> translations keyed by BCP 47 locale
	 */
	private static function translations(string $root, array $keys): array {
		$dictionary = [];
		if ($keys === []) {
			return $dictionary;
		}
		foreach (self::LOCALES as $file => $locale) {
			$catalog = @file_get_contents("$root/l10n/$file.json");
			$translations = $catalog === false ? null : (json_decode($catalog, true)['translations'] ?? null);
			if (!is_array($translations)) {
				throw new RuntimeException("cannot read MCP App translations: $file");
			}
			foreach ($keys as $key) {
				$translation = $translations[$key] ?? null;
				if (!is_string($translation) || $translation === '') {
					throw new RuntimeException("missing MCP App translation in $file: $key");
				}
				$dictionary[$locale][$key] = $translation;
			}
		}
		return $dictionary;
	}
}
