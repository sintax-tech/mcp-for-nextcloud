<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Editing;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\Presentation\EditingMessages;
use OCA\Mcp\Modules\Files\Writing\ExpectedFile;
use OCA\Mcp\Modules\Files\Writing\PlannedOriginal;
use OCA\Mcp\Platform\FileAccess\ActorRoot;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\FileAccess\FileDigest;
use OCA\Mcp\Platform\FileAccess\NodeAccess;

/**
 * The protected replacement of a whole file, bound to the bytes its plan was made over. The original is hashed once for
 * the plan and once under the lock of the confirmed write, never over the read ceiling of files_read.
 */
final class PlannedReplacement {
	/**
	 * @param ProtectedFileReplacement $replacement the protected replacement of Files
	 * @param ActorRoot $roots bound actor roots
	 * @param FilesAccessGuard $visibility current scope and exclusion tags
	 * @param FileReadLimit $limit the read ceiling of files_read, files_edit and files_replace
	 * @param PlannedOriginal $planned signature of the original
	 */
	public function __construct(private ProtectedFileReplacement $replacement, private ActorRoot $roots, private FilesAccessGuard $visibility,
		private FileReadLimit $limit, private PlannedOriginal $planned) {
	}

	/**
	 * @param string $tool tool of the plan
	 * @param string $userId authenticated caller
	 * @param string $path path of the existing file
	 * @param string $content the new bytes
	 * @param string|null $etag ETag the file must still have, when the caller gave one
	 * @return array<string, mixed> the file that would be replaced, its backup and the plan_state, without any effect
	 * @throws ToolFailure when the file is refused, over the ceiling or changed meanwhile
	 */
	public function plan(string $tool, string $userId, string $path, #[\SensitiveParameter] string $content, ?string $etag): array {
		$plan = $this->replacement->inspect($userId, $path, $etag);
		$file = $plan['replaces'];
		$node = NodeAccess::requireFile(NodeAccess::get($this->roots->get($userId), $file['path'], $this->visibility));
		if ((int)$node->getId() !== $file['fileId'] || (string)$node->getEtag() !== $file['etag']) {
			throw new ToolFailure(CommonMessages::conflict());
		}
		$limit = $this->admit($file['size']);
		$read = FileDigest::measure($node, $limit);
		$this->admit($read['size']);
		return $plan + [PlanState::ARGUMENT => $this->planned->state($tool, $userId, $file, [$content], $read['sha256'])];
	}

	/**
	 * @param string $tool tool of the plan
	 * @param string $userId authenticated caller
	 * @param string $path path of the existing file
	 * @param string $content the new bytes
	 * @param bool $shared whether the user confirmed a write other people see
	 * @param string $etag ETag shown in the plan
	 * @param string $planState plan_state of the plan
	 * @return array<string, mixed> the read-back receipt, or the shared-write confirmation
	 * @throws ToolFailure when the file is refused, over the ceiling or not the one of the plan
	 */
	public function replace(string $tool, string $userId, string $path, #[\SensitiveParameter] string $content, bool $shared, string $etag, string $planState): array {
		$file = $this->replacement->inspect($userId, $path, $etag)['replaces'];
		$this->planned->assertRequest($tool, $userId, $file, [$content], $planState);
		$accepts = fn (string $sha256): bool => hash_equals($this->planned->state($tool, $userId, $file, [$content], $sha256), $planState);
		return $this->replacement->replacePlanned($userId, $file['path'], $content, $shared,
			ExpectedFile::planned($file['fileId'], $file['etag'], $this->admit($file['size']), $accepts));
	}

	/**
	 * @param int $size size of the original, in bytes; negative when the storage does not know it
	 * @return int the read ceiling
	 * @throws ToolFailure when the original is not known to be within it
	 */
	private function admit(int $size): int {
		$limit = $this->limit->maxBytes();
		return $size >= 0 && $size <= $limit ? $limit : throw new ToolFailure(EditingMessages::originalTooLarge($limit));
	}
}
