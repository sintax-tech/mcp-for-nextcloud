<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\NextcloudApi\Talk;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Finds MCP code that could reach the Talk routes creating a file room: GET /file/{fileId} and its public share
 * counterpart. Both are matched by the controller and action symbols and by the literal OCS paths, with a fixed
 * (v1) or a parametrized API version.
 */
final class TalkFileRouteUse {
	/** Controller and action symbols of the creating routes. */
	public const SYMBOLS = '/FilesIntegrationController|getRoomByFileId|getRoomByShareToken/';

	/** Literal paths of the creating routes, such as /apps/spreed/api/v1/file/ or api/{apiVersion}/file/. */
	public const PATHS = '~/apps/spreed/api/[^/\'"\s]*/(?:file|publicshare)(?:/|\b)|api/\{apiVersion\}/(?:file|publicshare)/~';

	/** Not instantiable: static checks only. */
	private function __construct() {
	}

	/**
	 * Whether one source names a creating route.
	 *
	 * @param string $source PHP source
	 * @return bool true when a symbol or a literal path of the routes appears
	 */
	public static function in(string $source): bool {
		return preg_match(self::SYMBOLS, $source) === 1 || preg_match(self::PATHS, $source) === 1;
	}

	/**
	 * The PHP files under a directory that name a creating route.
	 *
	 * @param string $directory directory to scan, such as the app's lib/
	 * @return list<string> paths of the offending files
	 */
	public static function filesUnder(string $directory): array {
		$offending = [];
		$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS));
		foreach ($files as $file) {
			if ($file->getExtension() === 'php' && self::in((string)file_get_contents($file->getPathname()))) {
				$offending[] = $file->getPathname();
			}
		}
		return $offending;
	}
}
