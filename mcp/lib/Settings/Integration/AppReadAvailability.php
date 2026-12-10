<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Settings\Integration;

use OCA\Mcp\Platform\Compat\AppEnablement;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use UnexpectedValueException;

/** Reads the native audience of a supported app. */
final class AppReadAvailability {
	/**
	 * @param IAppManager $apps official always-enabled list and installed version
	 * @param IAppConfig $config native enablement written before the app event
	 */
	public function __construct(private IAppManager $apps, private IAppConfig $config) {}

	/**
	 * The native setting in NC34 and NC35. The caller clears IAppConfig before sampling so a retry observes a
	 * concurrent enable/disable. AppManager's enabled-apps cache is private and clearAppsCache() leaves it intact.
	 * @param string $app Nextcloud app ID
	 * @return string 'yes', 'no' or a JSON list of group IDs
	 */
	public function setting(string $app): string {
		return $this->config->getValueString($app, 'enabled', 'no');
	}

	/**
	 * @param string $app Nextcloud app ID
	 * @param string $setting value sampled by setting()
	 * @return list<string>|null permitted group IDs; null is everyone, [] is unavailable
	 */
	public function audience(string $app, string $setting): ?array {
		$always = in_array($app, $this->apps->getAlwaysEnabledApps(), true);
		if (($setting === 'no' && !$always) || !AppEnablement::supported($this->apps, $app)) {
			return [];
		}
		if ($setting === 'yes' || $always) {
			return null;
		}
		$groups = json_decode($setting, true, flags: JSON_THROW_ON_ERROR);
		if (!is_array($groups) || !array_is_list($groups) || array_filter($groups, 'is_string') !== $groups) {
			throw new UnexpectedValueException('Invalid native app audience');
		}
		sort($groups, SORT_STRING);
		return array_values(array_unique($groups));
	}
}
