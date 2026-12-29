<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Audit;

use OCA\Mcp\Platform\Compat\AppEnablement;
use OCP\App\IAppManager;
use OCP\IConfig;

/** Whether the native Auditing app would keep a line now. MCP only tells; it changes neither the app nor the log. */
enum AuditLogState: string {
	/** The app is on and the server keeps its lines. */
	case Ready = 'ready';

	/** The app comes with Nextcloud, but disabled. */
	case AppDisabled = 'app';

	/** The app writes at the Info level, which the log level of the server discards; the default level does. */
	case LevelDiscards = 'level';

	/** Native ID of the Auditing app. */
	public const APP = 'admin_audit';

	/** Info, as the server numbers it; the default level is Warning. */
	private const INFO = 1;
	private const WARNING = 2;

	/**
	 * @param IAppManager $apps tells whether the Auditing app is enabled
	 * @param IConfig $config native system configuration, only read
	 * @return self state of the installation
	 */
	public static function of(IAppManager $apps, IConfig $config): self {
		if (!AppEnablement::forAnyone($apps, self::APP)) {
			return self::AppDisabled;
		}
		return self::level($config) <= self::INFO ? self::Ready : self::LevelDiscards;
	}

	/**
	 * The lowest level the server keeps for every line of the app. A condition limited to an account, a secret or a
	 * text does not cover all of them, so it is not counted.
	 *
	 * @param IConfig $config native system configuration
	 * @return int level, from 0 for debug
	 */
	private static function level(IConfig $config): int {
		$condition = $config->getSystemValue('log.condition', []);
		$condition = is_array($condition) ? $condition : [];
		if (in_array(self::APP, (array)($condition['apps'] ?? []), true)) {
			return 0;
		}
		foreach ((array)($condition['matches'] ?? []) as $match) {
			if (is_array($match) && in_array(self::APP, (array)($match['apps'] ?? []), true)
				&& array_diff(array_keys($match), ['apps', 'loglevel']) === []) {
				return (int)($match['loglevel'] ?? 0);
			}
		}
		$level = $config->getSystemValue('loglevel', self::WARNING);
		return is_numeric($level) ? (int)$level : self::WARNING;
	}
}
