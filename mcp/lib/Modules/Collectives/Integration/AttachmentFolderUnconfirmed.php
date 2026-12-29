<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Collectives\Integration;

use OCA\Mcp\Mcp\Tools\Results\PartialWriteFailure;
use OCA\Mcp\Modules\Collectives\Presentation\AttachmentMessages;

/** The attachment folder was requested from Nextcloud and could not be confirmed afterwards; no file was written. */
final class AttachmentFolderUnconfirmed extends PartialWriteFailure {
	/** Fixed wording, without the native cause. */
	public function __construct() {
		parent::__construct(AttachmentMessages::folderUnconfirmed());
	}
}
