<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Transfer;

use OCA\Mcp\Modules\Files\Presentation\CreationMessages;
use OCA\Mcp\Modules\Files\Presentation\TransferMessages;
use OCA\Mcp\Platform\FileAccess\InlineTransferLimit;

/** Plans files_upload_base64 without any effect: the new file, its folder, and the size and type of the content. */
final class UploadBase64Preview {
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
		$target = $this->receiver->inspectNew($userId, (string)$arguments['path']);
		$cut = (int)strrpos($target['path'], '/');
		return [
			'action' => 'files_upload_base64',
			'path' => $target['path'],
			'name' => substr($target['path'], $cut + 1),
			'folder' => $cut === 0 ? '/' : substr($target['path'], 0, $cut),
		] + $this->content->describe($bytes, $limit) + [
			'access' => $target['access'],
			'shared' => $target['shared'],
			'requiresSharedConfirmation' => $target['requiresSharedConfirmation'],
			'recoverable' => true,
			'consequence' => CreationMessages::planNewFileConsequence(),
			'message' => TransferMessages::planUpload(),
		];
	}
}
