<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants;

/** Reports the installation-level News compatibility gate to the matrix and inspector. */
interface NewsAvailability {
	public const VERSION = 'news_version';
	public const API = 'news_api';

	/** @return string|null Compatibility gate code, or null to use normal app enablement checks. */
	public function incompatibility(): ?string;

	/** @return string|null Installed version when this probe reports its version gate. */
	public function unsupportedVersion(): ?string;
}
