<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Settings\Integration;

use OCA\Mcp\Platform\Compat\AppEnablement;
use OCP\App\IAppManager;

/** Reads the native audience of a supported app. */
final class AppReadAvailability {
	/** @param IAppManager $apps official enablement, restrictions and installed version */
	public function __construct(private IAppManager $apps) {}

	/**
	 * @param string $app Nextcloud app ID
	 * @return list<string>|null permitted group IDs; null is everyone, [] is unavailable
	 */
	public function audience(string $app): ?array {
		if (!AppEnablement::forAnyone($this->apps, $app)) {
			return [];
		}
		$groups = $this->apps->getAppRestriction($app);
		sort($groups, SORT_STRING);
		return $groups === [] ? null : array_values(array_unique($groups));
	}
}
