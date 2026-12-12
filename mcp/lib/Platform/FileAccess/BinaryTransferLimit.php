<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\FileAccess;

/**
 * The one size limit that governs every binary transfer in both directions (upload arguments and download blobs),
 * counted in bytes of decoded content, so base64 transport inflation never bypasses it.
 */
interface BinaryTransferLimit {
	/** @return int the effective limit in bytes */
	public function maxBytes(): int;
}
