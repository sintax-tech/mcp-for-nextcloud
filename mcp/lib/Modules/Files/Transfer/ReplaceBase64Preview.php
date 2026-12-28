<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Transfer;

use OCA\Mcp\Modules\Files\Presentation\TransferMessages;
use OCA\Mcp\Platform\FileAccess\InlineTransferLimit;

/**
 * Plans files_replace_base64 without any effect: the file as it is now with the ETag and plan_state to confirm, its pre-write copy or
 * the administrator suspension of it, and the size and type of the new content.
 */
final class ReplaceBase64Preview {
	/**
	 * @param FileReceiver $receiver the writer of received bytes, here only inspecting
	 * @param ReceivedContentPlan $content the description of the content
	 * @param InlineTransferLimit $limit the size limit of a file inside a call
	 */
	public function __construct(private FileReceiver $receiver, private ReceivedContentPlan $content, private InlineTransferLimit $limit) {
	}

	/**
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @param string $userId authenticated caller
	 * @return array<string, mixed> the read-only plan
	 */
	public function plan(#[\SensitiveParameter] array $arguments, string $userId): array {
		$limit = $this->limit->bytes();
		$bytes = Base64Content::decode((string)$arguments['content_base64'], $limit);
		$file = $this->receiver->planExisting($userId, (string)$arguments['path'], $bytes, isset($arguments['etag']) ? (string)$arguments['etag'] : null);
		return ['action' => 'files_replace_base64', 'etag' => $file['replaces']['etag']] + $file + $this->content->describe($bytes, $limit)
			+ ['message' => TransferMessages::planReplace()];
	}
}
