<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Collectives\Attaching;

use OCA\Mcp\Platform\FileAccess\UploadSizeLimit;
use OCA\Mcp\Platform\Php\IniQuantity;
use OCP\IConfig;

/** How many bytes one attachment copy may hold in memory now, read again before every copy. */
final class AttachmentBudget {
	/** @param IConfig $config existing upload limit */
	public function __construct(private IConfig $config) {
	}

	/** @return int checkout byte ceiling, also bounded by headroom for the in-process binary copy */
	public function bytes(): int {
		$configured = UploadSizeLimit::configured($this->config);
		// Keep the same byte ceiling as checkout, including its PHP post ceiling, for this in-process copy.
		$post = UploadSizeLimit::postBytes();
		$memory = IniQuantity::parse((string)ini_get('memory_limit'));
		// Leave headroom for Nextcloud hooks and copies of the PHP string in the native writer.
		$available = $memory->unlimited() ? $configured
			: intdiv(max(0, $memory->bytes() - memory_get_usage(true) - 16 * 1024 * 1024), 3);
		return min($configured, $post > 0 ? $post : $configured, $available);
	}
}
