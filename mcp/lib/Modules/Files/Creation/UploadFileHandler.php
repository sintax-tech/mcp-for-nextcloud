<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Creation;

use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Access\FileTypes\FileTypeDenied;
use OCA\Mcp\Access\FileTypes\FileWritePolicyUnavailable;

use OCA\Mcp\Modules\Files\Creation\FileCreation;
use OCP\Files\Folder;

/** Owns files_upload planning and confirmation, with and without an attached file object. */
final class UploadFileHandler {
	/**
	 * @param FileCreation $creation Resolved target and guarded creation service.
	 * @param ?FileImport $import optional server-side download of an attached file
	 */
	public function __construct(private FileCreation $creation, private ?FileImport $import = null) {
	}

	/**
	 * @param Folder $root Owner's root.
	 * @param string $userId Owner.
	 * @param string $path Destination.
	 * @param int|null $size Declared bytes.
	 * @param array{download_url:string, file_id:string, mime_type?:string, file_name?:string}|null $file Attached file the server downloads itself, null for the upload link.
	 * @return array<string, mixed> Plan without effects.
	 * @throws ArgumentValidationException If the path or filename is invalid.
	 * @throws ToolFailure If destination access, size or storage refuses.
	 * @throws FileTypeDenied If policy refuses the final name.
	 * @throws FileWritePolicyUnavailable If the policy cannot be read.
	 */
	public function plan(Folder $root, string $userId, string $path, ?int $size, ?array $file = null): array {
		return $file === null
			? $this->creation->planUpload($root, $userId, $path, $size)
			: ($this->import ?? throw new \LogicException('FileImport is not wired'))->plan($root, $userId, $path, $file, $size);
	}

	/**
	 * @param Folder $root Owner's root.
	 * @param string $userId Owner.
	 * @param string $path Destination.
	 * @param int|null $size Declared bytes.
	 * @param bool $confirmed Shared-write confirmation.
	 * @param array{download_url:string, file_id:string, mime_type?:string, file_name?:string}|null $file Attached file the server downloads itself, null for the upload link.
	 * @return array<string, mixed> Receipt or single-use link.
	 * @throws ArgumentValidationException If the path or filename is invalid.
	 * @throws ToolFailure If destination access, size, lock or storage refuses.
	 * @throws FileTypeDenied If policy refuses the final name.
	 * @throws FileWritePolicyUnavailable If the policy cannot be read.
	 */
	public function execute(Folder $root, string $userId, string $path, ?int $size, bool $confirmed, ?array $file = null): array {
		return $file === null
			? $this->creation->upload($root, $userId, $path, $size, $confirmed)
			: ($this->import ?? throw new \LogicException('FileImport is not wired'))->execute($root, $userId, $path, $file, $confirmed, $size);
	}
}
