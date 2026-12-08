<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Creation;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Access\FileTypes\FileTypeDenied;
use OCA\Mcp\Access\FileTypes\FileWritePolicyUnavailable;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Platform\FileAccess\SharedWriteGuard;
use OCP\Files\Folder;

/**
 * The files_upload flow with a `file` object: a chat host (ChatGPT through `openai/fileParams`, sandboxed
 * clients such as Mistral's Vibe Work the same way) attached a file to the conversation and cannot perform the
 * upload HTTP request itself, so on confirmation the server downloads the download_url and writes the bytes.
 *
 * The same admission as the link flow of {@see FileCreation}: the name is one Nextcloud accepts and still free,
 * the folder exists, is visible and creatable, the shared-write confirmation applies, and the byte ceiling is
 * the existing upload limit — no new size limit exists for this path.
 */
final class FileImport {
	public function __construct(
		private SharedWriteGuard $guard,
		private NodeAccessInfo $access,
		private \OCA\Mcp\Modules\Files\Checkout\CheckoutService $checkout,
		private FileCreation $creation,
		private RemoteFileDownloader $downloader,
	) {}

	/**
	 * The plan of the import: the same checks as the upload plan, and the source the server will download,
	 * without fetching anything. The download_url itself is never echoed back.
	 *
	 * @param Folder $root the user's folder
	 * @param string $userId authenticated user
	 * @param string $path full path of the new file
	 * @param array{download_url:string, file_id:string, mime_type?:string, file_name?:string} $file the attached file as the host sent it
	 * @param int|null $size declared size, null when the agent did not say
	 * @return array<string, mixed>
	 * @throws ArgumentValidationException for a path that names no file Nextcloud accepts
	 * @throws ToolFailure for a taken name, a missing or read-only folder, the backup folder or a size over the limit
	 * @throws FileTypeDenied If policy refuses the final name.
	 * @throws FileWritePolicyUnavailable If the policy cannot be read.
	 */
	public function plan(Folder $root, string $userId, string $path, array $file, ?int $size): array {
		$target = $this->creation->target($root, $path);
		$shared = $this->guard->guard($target['folder'], $userId, $target['path'], false);
		FileCreation::assertCreatable($target['folder']);
		$limit = $this->assertSize($size);
		return [
			'action' => 'files_upload',
			'path' => $target['path'],
			'name' => $target['name'],
			'folder' => $target['folderPath'],
		] + ($size === null ? [] : ['size' => $size]) + [
			'import' => array_intersect_key($file, ['file_id' => true, 'mime_type' => true, 'file_name' => true]),
			'uploadMaxBytes' => $limit,
			'access' => $this->access->describe($target['folder'], $userId),
			'shared' => $shared === null ? [] : [$shared],
			'requiresSharedConfirmation' => $shared !== null,
			'recoverable' => true,
			'consequence' => \OCA\Mcp\Modules\Files\Presentation\CreationMessages::planNewFileConsequence(),
			'message' => \OCA\Mcp\Modules\Files\Presentation\CreationMessages::planImport(),
		];
	}

	/**
	 * The confirmed import: the same checks as the plan, then the server downloads the attached file itself
	 * (SSRF-guarded, bounded by the upload limit) and writes the bytes; the name is never taken over.
	 *
	 * @param Folder $root the user's folder
	 * @param string $userId authenticated user
	 * @param string $path full path of the new file
	 * @param array{download_url:string, file_id:string, mime_type?:string, file_name?:string} $file the attached file as the host sent it
	 * @param bool $confirmed whether the caller passed confirm_shared
	 * @param int|null $size declared size
	 * @return array<string, mixed> the receipt of {@see FileCreation::receipt()}, or the shared-write confirmation
	 * @throws ArgumentValidationException for a path that names no file Nextcloud accepts
	 * @throws ToolFailure as {@see self::plan()}, when the download is refused or over the limit, and as {@see FileCreation::write()}
	 * @throws FileTypeDenied If policy refuses the final name.
	 * @throws FileWritePolicyUnavailable If the policy cannot be read.
	 */
	public function execute(Folder $root, string $userId, string $path, array $file, bool $confirmed, ?int $size): array {
		$target = $this->creation->target($root, $path);
		if (($payload = $this->guard->guard($target['folder'], $userId, $target['path'], $confirmed)) !== null) {
			return $payload;
		}
		FileCreation::assertCreatable($target['folder']);
		$this->assertSize($size);
		$bytes = $this->downloader->fetch($file);
		return $this->creation->receipt($target, $this->creation->write($target['folder'], $target['name'], $bytes, $userId), $userId);
	}

	/**
	 * @param int|null $size declared size of the file
	 * @return int the upload limit in bytes
	 * @throws ToolFailure when the declared size is over it
	 */
	private function assertSize(?int $size): int {
		$limit = $this->checkout->maxBytes();
		if ($size !== null && $size > $limit) {
			throw new ToolFailure(\OCA\Mcp\Modules\Files\Presentation\CheckoutMessages::uploadTooLarge($limit));
		}
		return $limit;
	}
}
