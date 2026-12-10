<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\News\Integration;

use Closure;
use OCA\Mcp\Access\Grants\NewsAvailability;
use OCA\Mcp\Mcp\Tools\CapabilityProbe;
use OCA\Mcp\Platform\Compat\AppEnablement;
use OCP\App\IAppManager;
use OCP\Util;
use Throwable;

/** Fail-closed, lazy native API detection; no News service is resolved during catalogue discovery. */
final class NewsCapabilities implements CapabilityProbe, NewsAvailability {
	/** Capability key required by every News tool. */
	public const KEY = 'news.native';
	/** Baseline releases pinned by the source contract and default integration cells. */
	public const PROVEN = [34 => '28.7.0', 35 => '29.0.0'];
	/** First News release line outside the native API contract. */
	private const EXCLUSIVE_MAXIMUM = '30.0.0';

	private ?Closure $nativeProbe;
	private ?string $status = null;
	private ?string $unsupportedVersion = null;

	private const SUPPORTED = 'supported';
	private const DISABLED = 'disabled';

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

	/** @return bool Whether News is enabled, within the proven release line, and exposes the native surface. */
	public function native(): bool {
		return $this->status() === self::SUPPORTED;
	}

	/** {@inheritDoc} */
	public function incompatibility(): ?string {
		try {
			$status = $this->status();
			return match ($status) {
				self::VERSION, self::API => $status,
				default => null,
			};
		} catch (Throwable) {
			return self::API;
		}
	}

	/** {@inheritDoc} */
	public function unsupportedVersion(): ?string {
		return $this->incompatibility() === self::VERSION ? $this->unsupportedVersion : null;
	}

	/** @return string Installation status, evaluated once after a successful check. */
	private function status(): string {
		return $this->status ??= $this->detect();
	}

	/** @return string Availability or the first blocking installation condition. */
	private function detect(): string {
		$version = (string)$this->apps->getAppVersion('news');
		if ($version === '') {
			return AppEnablement::forAnyone($this->apps, 'news') ? self::API : self::DISABLED;
		}
		if (version_compare($version, AppEnablement::MINIMUM_VERSIONS['news'], '<')) {
			// The shared optional-app gate already reports versions below the minimum.
			return self::DISABLED;
		}
		$major = $this->nextcloudMajor ?? (int)Util::getVersion()[0];
		if (!isset(self::PROVEN[$major]) || version_compare($version, self::EXCLUSIVE_MAXIMUM, '>=')) {
			$this->unsupportedVersion = $version;
			return self::VERSION;
		}
		if (!AppEnablement::forAnyone($this->apps, 'news')) {
			return self::DISABLED;
		}
		if ($this->nativeProbe === null) {
			return (new NewsSurface())->supported() ? self::SUPPORTED : self::API;
		}
		foreach (NewsSurface::MEMBERS as [$class, $member]) {
			if (!($this->nativeProbe)($class, $member)) {
				return self::API;
			}
		}
		return self::SUPPORTED;
	}
}
