<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office;

/** An OOXML package this app does not open: the reason is a stable code a reader or an editor turns into its answer. */
final class OfficeRefusal extends \RuntimeException {
	/** Encrypted or password-protected: an OLE compound file, not a zip. */
	public const ENCRYPTED = 'encrypted';
	/** Not a readable zip, or a part this app needs is missing. */
	public const MALFORMED = 'malformed';
	/** Past a ceiling of {@see OfficeLimits}. */
	public const TOO_LARGE = 'too_large';
	/** A part declares a DTD. */
	public const DTD = 'dtd';

	/** What is refused when the detail is {@see self::COMPATIBILITY}: markup compatibility in a relationship part. */
	public const COMPATIBILITY = 'compatibility';

	/** @param string $reason one of the constants @param string $detail what was found: for the log, or {@see self::COMPATIBILITY} */
	public function __construct(public readonly string $reason, public readonly string $detail = '') {
		parent::__construct($reason . ($detail === '' ? '' : ': ' . $detail));
	}
}
