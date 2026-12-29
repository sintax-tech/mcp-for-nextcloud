<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Activity;

use OCP\IAppConfig;

/** Installation-wide switch for publishing MCP writes to the Activity of the account that made them. */
final class WriteActivitySetting {
	public const CONFIG_KEY = 'write_activity_enabled';

	/** @param IAppConfig $config native app configuration */
	public function __construct(private IAppConfig $config) {
	}

	/** @return bool false by default and when the setting cannot be read */
	public function enabled(): bool {
		try {
			return $this->config->getValueBool('mcp', self::CONFIG_KEY, false);
		} catch (\Throwable) {
			return false;
		}
	}

	/** @param bool $enabled whether to publish the next writes */
	public function setEnabled(bool $enabled): void {
		$this->config->setValueBool('mcp', self::CONFIG_KEY, $enabled);
	}
}
