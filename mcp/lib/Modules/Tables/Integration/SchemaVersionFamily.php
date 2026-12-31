<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

/** Routes only evidence-bounded native families, independently of actor grants. */
final class SchemaVersionFamily {
	/** @var array<string,string> Stable Tables versions and their proven profiles on Nextcloud 33–35. */
	private const MODERN = ['2.2.2' => '2.2.2', '2.3.1' => '2.3.2', '2.3.2' => '2.3.2', '2.4.0' => '2.4.0', '2.5.0' => '2.4.0'];

	/**
	 * @param string $version Installed Tables version.
	 * @param int $major Installed Nextcloud major.
	 * @return string|null Proven profile, or no schema/sharing capability.
	 */
	public static function of(string $version, int $major): ?string {
		if (in_array($major, [33, 34, 35], true)) return self::MODERN[$version] ?? null;
		return $major === 32 && $version === '1.0.10' ? '1.0.10' : null;
	}

	/**
	 * @param int $major Installed Nextcloud major.
	 * @return list<string> Proven Tables versions on this server.
	 */
	public static function supportedVersions(int $major): array {
		if (in_array($major, [33, 34, 35], true)) return array_keys(self::MODERN);
		return $major === 32 ? ['1.0.10'] : [];
	}

	/**
	 * @param string $profile Proven native profile.
	 * @return bool Whether the native DTO preserves description zero and normalizes selection halves together.
	 */
	public static function modernDto(string $profile): bool {
		return in_array($profile, ['2.3.2', '2.4.0'], true);
	}
}
