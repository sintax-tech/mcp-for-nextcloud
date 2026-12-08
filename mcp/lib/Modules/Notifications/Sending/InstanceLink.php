<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notifications\Sending;

use InvalidArgumentException;
use OCA\Mcp\Modules\Notifications\Presentation\SendingMessages;
use OCP\IConfig;
use OCP\IURLGenerator;

/**
 * The link a notifications_send call may carry: a URL of this Nextcloud instance only (decision D3).
 *
 * The instance is what the administrator configured, never what a request header claims: the host must be one of the
 * literal trusted_domains (wildcard entries are not honoured, so they never widen the check) or the host of
 * overwrite.cli.url, a port other than the scheme's default must be declared with that host, and the path must stay
 * below the instance web root. A path that starts with "/" is made absolute
 * from overwrite.cli.url, or from the URL generator when that is unset, and is then checked the same way. Only http and
 * https are accepted, without user information, whitespace or control characters.
 */
final class InstanceLink {
	/** Longest link the native notification stores. */
	public const MAX_LENGTH = 4000;

	/**
	 * @param IConfig $config system trusted_domains and overwrite.cli.url
	 * @param IURLGenerator $urls web root and absolute URL of a path
	 */
	public function __construct(private IConfig $config, private IURLGenerator $urls) {
	}

	/**
	 * @param string $link the link the caller gave
	 * @return string the absolute URL of this instance the notification opens
	 * @throws InvalidArgumentException with the client-safe refusal when the link is not a URL of this instance
	 */
	public function absolute(string $link): string {
		if ($link === '' || strlen($link) > self::MAX_LENGTH || preg_match('/[\x00-\x20\x7F]/', $link) === 1 || !mb_check_encoding($link, 'UTF-8')) {
			throw new InvalidArgumentException(SendingMessages::foreignLink());
		}
		$absolute = str_starts_with($link, '/') && !str_starts_with($link, '//') ? $this->fromPath($link) : $link;
		if (strlen($absolute) > self::MAX_LENGTH || !$this->ownInstance($absolute)) {
			throw new InvalidArgumentException(SendingMessages::foreignLink());
		}
		return $absolute;
	}

	/**
	 * @param string $path absolute path on the instance, with query or fragment
	 * @return string the URL of that path on the configured instance
	 */
	private function fromPath(string $path): string {
		$cli = rtrim(trim((string)$this->config->getSystemValueString('overwrite.cli.url', '')), '/');
		if ($cli !== '') {
			$webroot = rtrim((string)(parse_url($cli, PHP_URL_PATH) ?? ''), '/');
			return $webroot !== '' && str_starts_with($path, $webroot . '/') ? substr($cli, 0, -strlen($webroot)) . $path : $cli . $path;
		}
		$webroot = rtrim($this->urls->getWebroot(), '/');
		return $this->urls->getAbsoluteURL($webroot !== '' && str_starts_with($path, $webroot . '/') ? substr($path, strlen($webroot)) : $path);
	}

	/**
	 * @param string $url absolute URL
	 * @return bool whether it is http(s), without user information, on a configured host and below the web root
	 */
	private function ownInstance(string $url): bool {
		$parts = parse_url($url);
		if (!is_array($parts) || !in_array(strtolower((string)($parts['scheme'] ?? '')), ['http', 'https'], true)
			|| !isset($parts['host']) || $parts['host'] === '' || isset($parts['user']) || isset($parts['pass'])) {
			return false;
		}
		$host = strtolower($parts['host']);
		$default = ['http' => 80, 'https' => 443][strtolower($parts['scheme'])];
		// A port other than the scheme's default must be declared with the host; a bare host never opens other ports.
		$authority = isset($parts['port']) && $parts['port'] !== $default ? $host . ':' . $parts['port'] : $host;
		if (!in_array($authority, $this->hosts(), true)) {
			return false;
		}
		$webroot = rtrim($this->webroot(), '/');
		$path = (string)($parts['path'] ?? '/');
		return $webroot === '' || $path === $webroot || str_starts_with($path, $webroot . '/');
	}

	/** @return list<string> lower-case literal hosts (with port when configured) the administrator declared */
	private function hosts(): array {
		$domains = $this->config->getSystemValue('trusted_domains', []);
		$hosts = [];
		foreach (is_array($domains) ? $domains : [] as $domain) {
			if (is_string($domain) && trim($domain) !== '' && !str_contains($domain, '*')) {
				$hosts[] = strtolower(trim($domain));
			}
		}
		$cli = parse_url(trim((string)$this->config->getSystemValueString('overwrite.cli.url', '')));
		if (is_array($cli) && isset($cli['host']) && $cli['host'] !== '') {
			$default = ['http' => 80, 'https' => 443][strtolower((string)($cli['scheme'] ?? ''))] ?? null;
			$hosts[] = strtolower($cli['host']) . (isset($cli['port']) && $cli['port'] !== $default ? ':' . $cli['port'] : '');
		}
		return $hosts;
	}

	/** @return string web root of the instance: the path of overwrite.cli.url, or the generator's when that is unset */
	private function webroot(): string {
		$cli = trim((string)$this->config->getSystemValueString('overwrite.cli.url', ''));
		return $cli !== '' ? (string)(parse_url($cli, PHP_URL_PATH) ?? '') : $this->urls->getWebroot();
	}
}
