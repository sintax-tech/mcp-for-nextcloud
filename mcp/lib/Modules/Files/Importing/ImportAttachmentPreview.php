<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Importing;

use OCA\Mcp\Modules\Files\Creation\ProtectedFileDestination;
use OCA\Mcp\Modules\Files\Presentation\CreationMessages;
use OCA\Mcp\Modules\Files\Presentation\ImportMessages;
use OCA\Mcp\Platform\FileAccess\NodeAccess;

/**
 * Plans files_import_attachment without any effect: no name resolution, no connection, no write and no URL in the
 * plan. It shows the new file, its folder, what the client declared of the attachment (name and type), the origin
 * host and the limit; the size is known only once the bytes arrive.
 */
final class ImportAttachmentPreview {
	/**
	 * @param AttachmentAdmission $admission switch, transport, grants and attachment shape
	 * @param ProtectedFileDestination $destination the protected new-file destination
	 */
	public function __construct(private AttachmentAdmission $admission, private ProtectedFileDestination $destination) {
	}

	/**
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @param string $userId authenticated caller
	 * @return array<string, mixed> the read-only plan
	 */
	public function plan(#[\SensitiveParameter] array $arguments, string $userId): array {
		[$attachment, $limit] = $this->admission->admit($arguments['file'], $userId, 'create');
		$target = NodeAccess::run(fn (): array => $this->destination->inspect($userId, (string)$arguments['path']));
		$cut = (int)strrpos($target['path'], '/');
		return [
			'action' => 'files_import_attachment',
			'path' => $target['path'],
			'name' => substr($target['path'], $cut + 1),
			'folder' => $cut === 0 ? '/' : substr($target['path'], 0, $cut),
			'attachment' => AttachmentPlan::describe($attachment),
			'maxBytes' => $limit,
			'access' => $target['access'],
			'shared' => $target['shared'],
			'requiresSharedConfirmation' => $target['requiresSharedConfirmation'],
			'recoverable' => true,
			'downloadsAfterConfirmation' => true,
			'consequence' => CreationMessages::planNewFileConsequence(),
			'message' => ImportMessages::planImport(),
		];
	}
}
