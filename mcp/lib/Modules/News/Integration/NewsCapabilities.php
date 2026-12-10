<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\News\Integration;

use Closure;
use OCA\Mcp\Mcp\Tools\CapabilityProbe;
use OCA\Mcp\Platform\Compat\AppEnablement;
use OCP\App\IAppManager;
use OCP\Util;

/** Fail-closed, lazy native API detection; no News service is resolved during catalogue discovery. */
final class NewsCapabilities implements CapabilityProbe {
	/** Capability key required by every News tool. */
	public const KEY = 'news.native';
	/** Exact releases proved in containers per Nextcloud major. */
	public const PROVEN = [34 => '28.7.0', 35 => '29.0.0'];
	/** Exclusive upper version bound per server major. */
	private const EXCLUSIVE_MAXIMUM = [34 => '29.0.0', 35 => '30.0.0'];

	private ?Closure $nativeProbe;

	/**
	 * @param IAppManager $apps Installed/enabled News version.
	 * @param int|null $nextcloudMajor Server major, null to read the public version API.
	 * @param callable(string, string): bool|null $nativeProbe Test seam; null verifies {@see NewsSurface::supported()}.
	 */
	public function __construct(
		private IAppManager $apps,
		private ?int $nextcloudMajor = null,
		?callable $nativeProbe = null,
	) {
		$this->nativeProbe = $nativeProbe === null ? null : Closure::fromCallable($nativeProbe);
	}

	/** {@inheritDoc} */
	public function keys(): array {
		return [self::KEY];
	}

	/**
	 * {@inheritDoc}
	 *
	 * An unknown key is false. Exceptions from the version check or probe propagate to the registry, which fails closed.
	 */
	public function supports(string $key): bool {
		return $key === self::KEY && $this->native();
	}

	/** @return bool Whether News is enabled, within the proven release line, and exposes the expected native surface. */
	public function native(): bool {
		if (!$this->supportsVersion()) {
			return false;
		}
		if ($this->nativeProbe === null) {
			return (new NewsSurface())->supported();
		}
		foreach (NewsSurface::MEMBERS as [$class, $member]) {
			if (!($this->nativeProbe)($class, $member)) {
				return false;
			}
		}
		return true;
	}

	/** @return bool Whether News is enabled for anyone and within the proven release range for this server major. */
	private function supportsVersion(): bool {
		$version = (string)$this->apps->getAppVersion('news');
		if ($version === '') {
			return false;
		}
		$major = $this->nextcloudMajor ?? (int)Util::getVersion()[0];
		$minimum = self::PROVEN[$major] ?? null;
		$maximum = self::EXCLUSIVE_MAXIMUM[$major] ?? null;
		return $minimum !== null && $maximum !== null && version_compare($version, $minimum, '>=')
			&& version_compare($version, $maximum, '<') && AppEnablement::forAnyone($this->apps, 'news');
	}
}
