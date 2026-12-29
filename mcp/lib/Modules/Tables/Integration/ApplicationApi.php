<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

/** Exact application surface proven on Tables 2.5.0. */
final class ApplicationApi {
	public const KEY = 'tables.native_application_api';
	public const VERSION = '2.5.0';

	/** @var list<string> Tools hidden together when the application surface is unavailable. */
	public const TOOLS = ['tables_list_applications', 'tables_read_application', 'tables_create_application',
		'tables_update_application', 'tables_set_application_items'];

	/**
	 * @param string $version Installed Tables version.
	 * @param int $major Installed Nextcloud major.
	 * @return bool Whether this exact application profile was reviewed on the supported server generation.
	 */
	public static function supports(string $version, int $major): bool {
		return $version === self::VERSION && in_array($major, [34, 35], true);
	}

	/** @return list<array> Application collaborators and their consumed native signatures. */
	public static function members(): array {
		return self::evidence()['members'];
	}

	/** @return bool Whether the installed application behavior matches the reviewed source hashes. */
	public static function pinned(): bool {
		$service = 'OCA\\Tables\\Service\\ContextService';
		if (!class_exists($service)) return false;
		$file = (new \ReflectionClass($service))->getFileName();
		if ($file === false) return false;
		$root = dirname($file, 2);
		foreach (self::evidence()['sources'] as $relative => $evidence) {
			$path = $root . '/' . $relative . '.php';
			if (!is_readable($path) || hash_file('sha256', $path) !== $evidence['sha256']) return false;
		}
		return true;
	}

	/** @return array Pinned archive, native source hashes and consumed signatures. */
	private static function evidence(): array {
		return json_decode((string)file_get_contents(dirname(__DIR__, 4) . '/appinfo/tables-application-api.json'), true, 32, JSON_THROW_ON_ERROR);
	}
}
