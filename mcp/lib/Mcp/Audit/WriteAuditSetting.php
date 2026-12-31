<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Audit;

use OCP\IAppConfig;

/** Installation-wide switch for recording MCP writes in the audit log of the server. */
final class WriteAuditSetting {
	public const CONFIG_KEY = 'write_audit_enabled';

	/** @param IAppConfig $config native app configuration */
	public function __construct(private IAppConfig $config) {
	}

	/**
	 * A setting that cannot be read is not the same as one turned off: whoever asks decides what to tell.
	 *
	 * @return bool false by default
	 * @throws \Throwable when the setting cannot be read
	 */
	public function enabled(): bool {
		return $this->config->getValueBool('mcp', self::CONFIG_KEY, false);
	}

	/** @param bool $enabled whether to record the next writes */
	public function setEnabled(bool $enabled): void {
		$this->config->setValueBool('mcp', self::CONFIG_KEY, $enabled);
	}
}
