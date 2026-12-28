<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Transfer;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Platform\FileAccess\InlineTransferLimit;

/** Runs files_replace_base64 once confirmed: decodes the content, then hands the bytes to the protected replacement. */
final class ReplaceBase64Handler {
	/**
	 * @param FileReceiver $receiver the writer of received bytes
	 * @param InlineTransferLimit $limit the size limit of a file inside a call
	 */
	public function __construct(private FileReceiver $receiver, private InlineTransferLimit $limit) {
	}

	/**
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @param string $userId authenticated caller
	 * @return array<string, mixed> the read-back receipt, or the shared-write confirmation
	 */
	public function handle(#[\SensitiveParameter] array $arguments, string $userId): array {
		PlanState::require($arguments);
		$bytes = Base64Content::decode((string)$arguments['content_base64'], $this->limit->bytes());
		return ToolResult::json($this->receiver->replace($userId, (string)$arguments['path'], $bytes,
			($arguments['confirm_shared'] ?? false) === true, (string)($arguments['etag'] ?? ''), (string)$arguments[PlanState::ARGUMENT]));
	}
}
