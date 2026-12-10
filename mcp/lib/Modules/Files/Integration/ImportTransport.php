<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Integration;

use OCP\IConfig;

/**
 * Whether this server's HTTP transport keeps the guarantees of an attachment download, read from config.php only.
 *
 * - `proxy`: a proxy resolves the host itself, so the address this app verified and pinned would not be the one
 *   reached; a configured proxy closes imports.
 * - `diagnostics.logging` and `profiler`: Nextcloud's HTTP client then records the target of each request, query
 *   included, in the event log and the profiler, which would keep the signed URL; either one closes imports.
 * - cURL with HTTPS and pinned name resolution (CURLOPT_RESOLVE): without them the download cannot be bounded and pinned.
 *
 * Nothing is changed in the server configuration: other apps keep theirs.
 */
final class ImportTransport {
	/** Reason code: a proxy is configured. */
	public const PROXY = 'proxy';
	/** Reason code: the diagnostics event log is on. */
	public const EVENT_LOG = 'diagnostics';
	/** Reason code: the profiler is on. */
	public const PROFILER = 'profiler';
	/** Reason code: cURL lacks HTTPS or pinned name resolution. */
	public const CURL = 'curl';

	/** @param IConfig $config the system configuration of config.php */
	public function __construct(private IConfig $config) {
	}

	/** @return list<string> the reasons this server cannot import, empty when it can */
	public function problems(): array {
		$problems = [];
		if ($this->config->getSystemValueString('proxy', '') !== '') {
			$problems[] = self::PROXY;
		}
		if ((bool)$this->config->getSystemValue('diagnostics.logging', false)) {
			$problems[] = self::EVENT_LOG;
		}
		if ((bool)$this->config->getSystemValue('profiler', false)) {
			$problems[] = self::PROFILER;
		}
		if (!self::curlReady()) {
			$problems[] = self::CURL;
		}
		return $problems;
	}

	/** @return bool whether the cURL extension speaks HTTPS and can pin a resolved address */
	private static function curlReady(): bool {
		if (!function_exists('curl_version') || !defined('CURLOPT_RESOLVE') || !defined('CURLOPT_LOW_SPEED_TIME')) {
			return false;
		}
		$version = curl_version();
		return is_array($version) && in_array('https', (array)($version['protocols'] ?? []), true);
	}
}
