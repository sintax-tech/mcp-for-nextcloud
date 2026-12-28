<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Transfer;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Creation\ProtectedFileDestination;
use OCA\Mcp\Modules\Files\Editing\PlannedReplacement;
use OCA\Mcp\Modules\Files\Presentation\TransferMessages;
use OCA\Mcp\Platform\FileAccess\NodeAccess;

/**
 * Writes bytes another component already received and validated, whatever channel brought them: a new file through the
 * protected creation of Files, or the content of an existing one through its protected replacement. Every scope,
 * exclusion, sharing, version, lock and backup rule stays in those two; this class adds no write of its own.
 */
final class FileReceiver {
	/** Tool the plan of a replacement is signed for. */
	private const REPLACE = 'files_replace_base64';

	/**
	 * @param ProtectedFileDestination $destination the protected new-file destination
	 * @param PlannedReplacement $replacement the protected replacement of Files, bound to its plan
	 */
	public function __construct(private ProtectedFileDestination $destination, private PlannedReplacement $replacement) {
	}

	/**
	 * @param string $userId authenticated caller
	 * @param string $path path of the new file
	 * @return array<string, mixed> the free destination and who can reach it, without any effect
	 */
	public function inspectNew(string $userId, string $path): array {
		return NodeAccess::run(fn (): array => $this->destination->inspect($userId, $path));
	}

	/**
	 * @param string $userId authenticated caller
	 * @param string $path path of the new file
	 * @param string $bytes the content
	 * @param bool $shared whether the user confirmed a write other people see
	 * @return array<string, mixed> the read-back receipt, or the shared-write confirmation
	 */
	public function create(string $userId, string $path, #[\SensitiveParameter] string $bytes, bool $shared): array {
		return NodeAccess::run(function () use ($userId, $path, $bytes, $shared): array {
			$target = $this->destination->inspect($userId, $path);
			return $this->destination->create($userId, $target['path'], $bytes, $shared, $target['folderId']);
		});
	}

	/**
	 * @param string $userId authenticated caller
	 * @param string $path path of the existing file
	 * @param string $bytes the new content
	 * @param string|null $etag ETag the file must still have, when the caller gave one
	 * @return array<string, mixed> the file that would be replaced, its backup and the plan_state, without any effect
	 */
	public function planExisting(string $userId, string $path, #[\SensitiveParameter] string $bytes, ?string $etag): array {
		return NodeAccess::run(fn (): array => $this->replacement->plan(self::REPLACE, $userId, $path, $bytes, $etag));
	}

	/**
	 * @param string $userId authenticated caller
	 * @param string $path path of the existing file
	 * @param string $bytes the new content
	 * @param bool $shared whether the user confirmed a write other people see
	 * @param string $etag ETag shown in the plan
	 * @param string $planState plan_state of the plan
	 * @return array<string, mixed> the read-back receipt, or the shared-write confirmation
	 * @throws ToolFailure without an ETag, or when the file changed since the plan
	 */
	public function replace(string $userId, string $path, #[\SensitiveParameter] string $bytes, bool $shared, string $etag, string $planState): array {
		if ($etag === '') {
			throw new ToolFailure(TransferMessages::etagRequired());
		}
		return NodeAccess::run(fn (): array => $this->replacement->replace(self::REPLACE, $userId, $path, $bytes, $shared, $etag, $planState));
	}
}
