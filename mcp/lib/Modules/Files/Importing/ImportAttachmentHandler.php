<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Importing;

use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Files\Creation\ProtectedFileDestination;
use OCA\Mcp\Platform\FileAccess\NodeAccess;

/**
 * Runs files_import_attachment once confirmed: the destination is inspected again as it is now, confirm_shared is
 * asked before anything is fetched, the attachment is downloaded once and the switch, transport and grants are read
 * again, the destination is checked again, and only then the new file is written, never over an existing name. A
 * failed download creates nothing; a write that fails after Nextcloud created the file names it and is not repeated.
 */
final class ImportAttachmentHandler {
	/**
	 * @param AttachmentAdmission $admission switch, transport, grants, attachment shape and the download source
	 * @param ProtectedFileDestination $destination the protected new-file destination
	 */
	public function __construct(private AttachmentAdmission $admission, private ProtectedFileDestination $destination) {
	}

	/**
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @param string $userId authenticated caller
	 * @return array<string, mixed> the read-back receipt, or the shared-write confirmation
	 */
	public function handle(#[\SensitiveParameter] array $arguments, string $userId): array {
		[$attachment, $limit] = $this->admission->admit($arguments['file'], $userId, 'create');
		$path = (string)$arguments['path'];
		$shared = ($arguments['confirm_shared'] ?? false) === true;
		return NodeAccess::run(function () use ($attachment, $limit, $userId, $path, $shared): array {
			$target = $this->destination->inspect($userId, $path);
			$receipt = $this->destination->createFrom($userId, $target['path'], $this->admission->source($attachment, $limit, $userId, 'create'), $shared, $target['folderId']);
			return ToolResult::json($receipt + (isset($receipt['outcome']) ? ['maxBytes' => $limit] : []));
		});
	}
}
