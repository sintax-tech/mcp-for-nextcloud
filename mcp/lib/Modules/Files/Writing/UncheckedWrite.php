<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Writing;

/** The server wrote without asking {@see PreWriteCheck}: the content is stored, but nobody knows what it replaced. */
final class UncheckedWrite extends \RuntimeException {
	/** Fixed diagnostic, without the path. */
	public function __construct() {
		parent::__construct('The pre-write signal did not run');
	}
}
