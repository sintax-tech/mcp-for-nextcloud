<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Integration;

use RuntimeException;

/** Thrown from the response headers of an attachment whose declared length passes the limit; it stops the transfer before the body. */
final class AttachmentTooLarge extends RuntimeException {
	/** A fixed message: the exception never carries the URL or the length. */
	public function __construct() {
		parent::__construct('Declared length over the limit');
	}
}
