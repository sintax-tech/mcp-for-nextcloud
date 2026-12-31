<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Activity\Integration;

use OCA\Mcp\Access\Grants\ActivityAvailability;
use OCA\Mcp\Mcp\Tools\CapabilityProbe;
use OCA\Mcp\Platform\Compat\AppEnablement;
use OCP\App\IAppManager;
use Throwable;

/** Installation-only, lazy Activity 7/8 surface capability; no server-version fallback. */
final class ActivityCapabilities implements CapabilityProbe, ActivityAvailability {
	private const MINIMUM = '7.0.0';
	private const EXCLUSIVE_MAXIMUM = '9.0.0';

	/** @var array{code:string,version?:string,minimum?:string,exclusiveMaximum?:string}|array{}|null Empty when supported. */
	private ?array $status = null;

	/**
	 * @param IAppManager $apps installed native app
	 * @param ActivitySurface $surface shared read signature
	 */
	public function __construct(private IAppManager $apps, private ActivitySurface $surface) {}
	/** @return list<string> this probe's only key */
	public function keys(): array { return ['activity.native']; }
	/**
	 * @param string $key requested key
	 * @return bool app within the verified range and safe shape
	 */
	public function supports(string $key): bool {
		return $key === 'activity.native' && $this->status() === [];
	}

	/** {@inheritDoc} */
	public function capabilityReason(): ?array {
		try {
			return $this->status() ?: null;
		} catch (Throwable) {
			return ['code' => 'activity_capability_unknown'];
		}
	}

	/** @return array{code:string,version?:string,minimum?:string,exclusiveMaximum?:string}|array{} Cached result of a completed probe. */
	private function status(): array {
		return $this->status ??= $this->detectReason() ?? [];
	}

	/** @return array{code:string,version?:string,minimum?:string,exclusiveMaximum?:string}|null The failed native check. */
	private function detectReason(): ?array {
		$version = (string)$this->apps->getAppVersion('activity');
		if ($version === '' || !AppEnablement::forAnyone($this->apps, 'activity')) {
			return ['code' => 'activity_unavailable'];
		}
		if (version_compare($version, self::MINIMUM, '<') || version_compare($version, self::EXCLUSIVE_MAXIMUM, '>=')) {
			return ['code' => 'activity_version', 'version' => $version,
				'minimum' => self::MINIMUM, 'exclusiveMaximum' => self::EXCLUSIVE_MAXIMUM];
		}
		return $this->surface->supported() ? null : ['code' => 'activity_api'];
	}
}
