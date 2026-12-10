<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Apps;

use OCP\IAppConfig;

/** Installation-wide switch for publishing and serving MCP Apps. */
final class ChatAppsSetting {
	public const CONFIG_KEY = 'chat_apps_enabled';

	/** @param IAppConfig $config native app configuration */
	public function __construct(private IAppConfig $config) {}

	/** @return bool true by default, false when the setting cannot be read */
	public function enabled(): bool {
		try {
			return $this->config->getValueBool('mcp', self::CONFIG_KEY, true);
		} catch (\Throwable) {
			return false;
		}
	}

	/** @param bool $enabled whether to publish and serve views */
	public function setEnabled(bool $enabled): void {
		$this->config->setValueBool('mcp', self::CONFIG_KEY, $enabled);
	}
}
