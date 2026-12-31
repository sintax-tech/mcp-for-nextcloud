<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Collectives\Integration;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\FileAccess\CommonMessages;

/** The page or its attachment folder is no longer the approved one; nothing was written. The answer stays opaque. */
final class AttachmentTargetChanged extends ToolFailure {
	/** Same answer as any other item that is not there. */
	public function __construct() {
		parent::__construct(CommonMessages::notFound());
	}
}
