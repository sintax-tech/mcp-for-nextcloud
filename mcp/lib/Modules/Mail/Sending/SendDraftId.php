<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Sending;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/** Identical draft identity for preview and confirmation, regardless of the argument spelling. */
final class SendDraftId {
	/** @param array<string,mixed> $arguments Validated tool arguments. @return int Draft message ID. */
	public static function from(array $arguments): int {
		$draft = $arguments['draft_id'] ?? $arguments['message_id'] ?? null;
		if ($draft === null || (isset($arguments['message_id']) && (int)$arguments['message_id'] !== (int)$draft)) {
			throw new ToolFailure(Translator::t('Pass draft_id or message_id. Both must identify the same draft when supplied together.'));
		}
		return (int)$draft;
	}
}
