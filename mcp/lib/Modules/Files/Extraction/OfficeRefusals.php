<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Extraction;

use OCA\Mcp\Modules\Files\Office\OfficeRefusal;
use OCA\Mcp\Modules\Files\Presentation\ReadingMessages;

/** What a read answers for an Office document it refuses on purpose: encrypted, past the package ceilings, or with markup compatibility in its relationships. */
final class OfficeRefusals {
	/** Static mapping only. */
	private function __construct() {
	}

	/**
	 * @param \Throwable $error what the extraction raised
	 * @return string|null lossless_reason of a deliberate refusal, null for any other failure
	 */
	public static function reason(\Throwable $error): ?string {
		if (!$error instanceof OfficeRefusal) {
			return null;
		}
		return match (true) {
			$error->reason === OfficeRefusal::ENCRYPTED => 'encrypted',
			$error->reason === OfficeRefusal::TOO_LARGE => 'document_too_large',
			$error->detail === OfficeRefusal::COMPATIBILITY => 'extraction_failed',
			default => null,
		};
	}

	/**
	 * @param \Throwable $error what the extraction raised
	 * @return string|null the client message of a deliberate refusal, null for any other failure
	 */
	public static function notice(\Throwable $error): ?string {
		return match (self::reason($error)) {
			'encrypted' => ReadingMessages::documentEncrypted(),
			'document_too_large' => ReadingMessages::documentTooLarge(),
			'extraction_failed' => ReadingMessages::documentCompatibility(),
			default => null,
		};
	}
}
