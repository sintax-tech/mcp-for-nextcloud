<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Importing;

use OCA\Mcp\Modules\Files\Editing\ProtectedFileReplacement;
use OCA\Mcp\Modules\Files\Presentation\ImportMessages;
use OCA\Mcp\Platform\FileAccess\NodeAccess;

/**
 * Plans files_replace_with_attachment without any effect: no name resolution, no connection, no copy and no write.
 * It shows the file that would be replaced (path, id, size, ETag), the pre-write copy or the administrator suspension
 * of Files, what the client declared of the attachment, the origin host and the limit; never the URL.
 */
final class ReplaceWithAttachmentPreview {
	/**
	 * @param AttachmentAdmission $admission switch, transport, grants and attachment shape
	 * @param ProtectedFileReplacement $replacement the protected replacement of Files
	 */
	public function __construct(private AttachmentAdmission $admission, private ProtectedFileReplacement $replacement) {
	}

	/**
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @param string $userId authenticated caller
	 * @return array<string, mixed> the read-only plan
	 */
	public function plan(#[\SensitiveParameter] array $arguments, string $userId): array {
		[$attachment, $limit] = $this->admission->admit($arguments['file'], $userId, 'edit');
		$file = NodeAccess::run(fn (): array => $this->replacement->inspect($userId, (string)$arguments['path'], isset($arguments['etag']) ? (string)$arguments['etag'] : null));
		return ['action' => 'files_replace_with_attachment'] + $file + [
			'attachment' => AttachmentPlan::describe($attachment),
			'maxBytes' => $limit,
			'downloadsAfterConfirmation' => true,
			'message' => ImportMessages::planReplace(),
		];
	}
}
