<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Importing;

use InvalidArgumentException;
use OCP\IConfig;

/**
 * The administrator's settings of chat attachment imports, edited on the administration page and never through occ:
 * whether imports are on (off until the administrator turns them on), the exact host names a download may come from,
 * and the largest attachment in whole MiB.
 *
 * The default origin is the file host of ChatGPT's uploaded and generated files, files.oaiusercontent.com, the only
 * file domain OpenAI documents for its network allowlists. A host is an exact DNS name, never a wildcard, an IP literal,
 * a port or a single label; anything else is refused when saved and ignored when read.
 */
final class AttachmentImportSettings {
	/** App config key of the switch, 'yes' or 'no'. */
	public const ENABLED_KEY = 'attachment_import_enabled';
	/** App config key of the allowed hosts, a JSON list of exact host names. */
	public const HOSTS_KEY = 'attachment_import_hosts';
	/** App config key of the largest attachment, in bytes. */
	public const MAX_BYTES_KEY = 'attachment_import_max_bytes';
	/** Hosts allowed until the administrator saves others. */
	public const DEFAULT_HOSTS = ['files.oaiusercontent.com'];
	/** Bytes per MiB. */
	public const MIB = 1024 * 1024;
	/** Largest attachment until the administrator saves another, in MiB. */
	public const DEFAULT_MIB = 20;
	/** Highest limit the page accepts, in MiB: the download goes to a temporary file, never whole into memory. */
	public const MAX_MIB = 512;
	/** Most hosts a list may hold. */
	public const MAX_HOSTS = 20;
	/** Exact DNS host name: at least two labels, letters, digits and hyphens, no label starting or ending with a hyphen. */
	private const HOST_PATTERN = '/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/';

	/** @param IConfig $config the app config the administrator writes */
	public function __construct(private IConfig $config) {
	}

	/** @return bool whether the administrator turned imports on */
	public function enabled(): bool {
		return $this->config->getAppValue('mcp', self::ENABLED_KEY, 'no') === 'yes';
	}

	/** @return list<string> the exact hosts a download may come from; the default list when nothing valid is stored */
	public function hosts(): array {
		$stored = $this->config->getAppValue('mcp', self::HOSTS_KEY, '');
		if ($stored === '') {
			return self::DEFAULT_HOSTS;
		}
		$decoded = json_decode($stored, true);
		if (!is_array($decoded) || !array_is_list($decoded)) {
			return [];
		}
		return array_values(array_filter($decoded, static fn (mixed $host): bool => is_string($host) && self::validHost($host)));
	}

	/** @return int the largest attachment in bytes; the default when nothing valid is stored, never above the maximum */
	public function maxBytes(): int {
		$stored = (int)$this->config->getAppValue('mcp', self::MAX_BYTES_KEY, (string)(self::DEFAULT_MIB * self::MIB));
		return $stored > 0 ? min($stored, self::MAX_MIB * self::MIB) : self::DEFAULT_MIB * self::MIB;
	}

	/**
	 * @param bool $enabled whether imports are on
	 * @param list<string> $hosts exact host names, lower case after trimming
	 * @param int $mib largest attachment in whole MiB, 1 to {@see self::MAX_MIB}
	 * @return void
	 * @throws InvalidArgumentException when a value is not acceptable; nothing is written then
	 */
	public function save(bool $enabled, array $hosts, int $mib): void {
		$normalized = [];
		foreach ($hosts as $host) {
			$host = is_string($host) ? strtolower(trim($host)) : '';
			if (!self::validHost($host)) {
				throw new InvalidArgumentException('Invalid host');
			}
			$normalized[$host] = true;
		}
		if (count($normalized) > self::MAX_HOSTS || $mib < 1 || $mib > self::MAX_MIB) {
			throw new InvalidArgumentException('Invalid settings');
		}
		$this->config->setAppValue('mcp', self::HOSTS_KEY, json_encode(array_keys($normalized), JSON_THROW_ON_ERROR));
		$this->config->setAppValue('mcp', self::MAX_BYTES_KEY, (string)($mib * self::MIB));
		$this->config->setAppValue('mcp', self::ENABLED_KEY, $enabled ? 'yes' : 'no');
	}

	/**
	 * @param string $host a candidate host name
	 * @return bool whether it is an exact DNS name the import may name: no wildcard, IP literal, port or single label
	 */
	public static function validHost(string $host): bool {
		return preg_match(self::HOST_PATTERN, $host) === 1 && filter_var($host, FILTER_VALIDATE_IP) === false;
	}
}
