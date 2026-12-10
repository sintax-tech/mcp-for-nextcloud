<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\NextcloudApi\News;

use OCA\Mcp\Tests\Unit\Contract\NextcloudApi\FixtureFile;

/** Optional News source pin extension for Nextcloud API fixtures and release checks. */
final class NewsFixturePins {
	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * Serializes the optional `newsSources` header entry when present in the fixture.
	 *
	 * @param array<string, mixed> $fixture Aggregate API fixture.
	 * @return string Formatted PHP literal line, or empty when absent.
	 */
	public static function header(array $fixture): string {
		return isset($fixture['newsSources']) ? "\t'newsSources' => " . FixtureFile::literal($fixture['newsSources']) . ",\n" : '';
	}

	/**
	 * Resolves the pinned News version from a fixture for oldest-covered checks.
	 *
	 * @param array<string, mixed> $fixture Aggregate API fixture.
	 * @param string $app Requested app ID.
	 * @return string|null Pinned News version, or null for any other app.
	 */
	public static function version(array $fixture, string $app): ?string {
		return $app === 'news' ? ($fixture['newsSources']['news']['version'] ?? null) : null;
	}
}
