<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Files\Importing;

use OCA\Mcp\Mcp\Tools\CapabilityProbe;
use OCA\Mcp\Modules\Files\Integration\AttachmentImportProbe;

/** Discovery-only seam for files.attachment_import; the real probe is tested against its settings and transport. */
final class AttachmentImportDiscoveryProbe implements CapabilityProbe {
	/** @param bool $enabled simulated installation with imports on and a qualifying transport */
	public function __construct(private bool $enabled = true) {}
	/** @return list<string> the attachment import key */
	public function keys(): array { return [AttachmentImportProbe::KEY]; }
	/** @param string $key requested capability @return bool explicit test state */
	public function supports(string $key): bool { return $key === AttachmentImportProbe::KEY && $this->enabled; }
}
