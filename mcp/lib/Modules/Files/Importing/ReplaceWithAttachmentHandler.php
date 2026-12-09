<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Importing;

use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Editing\ProtectedFileReplacement;
use OCA\Mcp\Modules\Files\Presentation\ImportMessages;
use OCA\Mcp\Platform\FileAccess\NodeAccess;

/**
 * Runs files_replace_with_attachment once confirmed, through the protected replacement of Files: the file is inspected
 * again as it is now (the ETag from the plan must still match), confirm_shared is asked before anything is
 * fetched, the attachment is downloaded once, the switch, transport and grants are read again, and only then the
 * pre-write copy (which checks the ETag read before the download), the single write and the read-back run. A failed
 * download leaves the file and its copies untouched; nothing is retried or rolled back.
 */
final class ReplaceWithAttachmentHandler {
	/**
	 * @param AttachmentAdmission $admission switch, transport, grants, attachment shape and the download source
	 * @param ProtectedFileReplacement $replacement the protected replacement of Files
	 */
	public function __construct(private AttachmentAdmission $admission, private ProtectedFileReplacement $replacement) {
	}

	/**
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @param string $userId authenticated caller
	 * @return array<string, mixed> the read-back receipt, or the shared-write confirmation
	 */
	public function handle(#[\SensitiveParameter] array $arguments, string $userId): array {
		[$attachment, $limit] = $this->admission->admit($arguments['file'], $userId, 'edit');
		$path = (string)$arguments['path'];
		$etag = (string)($arguments['etag'] ?? '');
		if ($etag === '') {
			throw new ToolFailure(ImportMessages::replacementEtagRequired());
		}
		$shared = ($arguments['confirm_shared'] ?? false) === true;
		return NodeAccess::run(function () use ($attachment, $limit, $userId, $path, $etag, $shared): array {
			$file = $this->replacement->inspect($userId, $path, $etag)['replaces'];
			$receipt = $this->replacement->replaceFrom($userId, $file['path'], $this->admission->source($attachment, $limit, $userId, 'edit'), $shared, $file['fileId'], $file['etag']);
			return ToolResult::json($receipt + (isset($receipt['outcome']) ? ['maxBytes' => $limit] : []));
		});
	}
}
