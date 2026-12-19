<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\FileAccess;

use OCA\Mcp\Platform\Php\IniQuantity;
use OCP\IConfig;

/** The existing checkout byte limit shared by file transfers. */
final class UploadSizeLimit {
	/** App preference used by checkout and uploads. */
	public const KEY = 'checkout_max_bytes';
	/** Default for an unset or invalid preference. */
	public const DEFAULT_BYTES = 50 * 1024 * 1024;

	/** @param IConfig $config Nextcloud application preferences @return int configured byte limit */
	public static function configured(IConfig $config): int {
		$bytes = (int)$config->getAppValue('mcp', self::KEY, (string)self::DEFAULT_BYTES);
		return $bytes > 0 ? $bytes : self::DEFAULT_BYTES;
	}

	/** @return int PHP post body ceiling, or zero when it is unlimited or unreadable */
	public static function postBytes(): int {
		return max(0, IniQuantity::parse((string)ini_get('post_max_size'))->bytes());
	}
}
