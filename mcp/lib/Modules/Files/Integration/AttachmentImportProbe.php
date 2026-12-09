<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Integration;

use OCA\Mcp\Mcp\Tools\CapabilityProbe;
use OCA\Mcp\Modules\Files\Importing\AttachmentImportSettings;

/**
 * The capability files.attachment_import: the administrator turned imports on with at least one allowed host, and the
 * transport keeps the download pinned, bounded and out of every request log ({@see ImportTransport}). Without it the
 * attachment tools do not exist on this installation, whatever the grants say.
 *
 * It reads the app's own settings from the app configuration Nextcloud already holds for the request, and config.php;
 * it builds no native service, opens no connection and reads no user state.
 */
final class AttachmentImportProbe implements CapabilityProbe {
	/** Capability key of the attachment tools. */
	public const KEY = 'files.attachment_import';

	/**
	 * @param AttachmentImportSettings $settings the administrator's switch and hosts
	 * @param ImportTransport $transport the server's HTTP transport profile
	 */
	public function __construct(private AttachmentImportSettings $settings, private ImportTransport $transport) {
	}

	/** {@inheritDoc} */
	public function keys(): array {
		return [self::KEY];
	}

	/** {@inheritDoc} */
	public function supports(string $key): bool {
		return $key === self::KEY && $this->settings->enabled() && $this->settings->hosts() !== [] && $this->transport->problems() === [];
	}
}
