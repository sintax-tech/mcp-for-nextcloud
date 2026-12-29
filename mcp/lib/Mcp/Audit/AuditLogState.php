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

/**
 * Whether the native Auditing app would keep a line now. MCP only tells; it changes neither the app nor the log.
 *
 * The server has no public API for the level it applies to a line, so only a plain log level gets an answer.
 */
enum AuditLogState: string {
	/** The app is on and the server keeps its lines. */
	case Ready = 'ready';

	/** The app comes with Nextcloud, but disabled. */
	case AppDisabled = 'app';

	/** The app writes at the Info level, which the log level of the server discards; the default level does. */
	case LevelDiscards = 'level';

	/** Rules by app, account, secret or text decide line by line: only the administrator can tell what they keep. */
	case Conditional = 'conditional';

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
		if (!in_array($config->getSystemValue('log.condition', []), [[], null, ''], true)) {
			return self::Conditional;
		}
		$level = $config->getSystemValue('loglevel', self::WARNING);
		return is_numeric($level) && (int)$level <= self::INFO ? self::Ready : self::LevelDiscards;
	}
}
