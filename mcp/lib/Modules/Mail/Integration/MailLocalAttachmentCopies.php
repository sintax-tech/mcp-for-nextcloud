<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Modules\Mail\Contracts\MailAttachmentCopies;

/** Copies bytes exactly as Mail's handleCloudAttachment does, through addFileFromString and native appdata. */
final class MailLocalAttachmentCopies implements MailAttachmentCopies {
	/** @param MailServices $services Enabled native Mail services. */
	public function __construct(private MailServices $services) {}
	/** {@inheritDoc} */
	public function create(string $userId, array $file, string $bytes): int {
		$copy = $this->services->attachmentService($userId)->addFileFromString($userId, $file['name'], $file['mime'], $bytes);
		$id = $copy->getId();
		if (!is_int($id) || $id <= 0) { throw new \RuntimeException('Invalid native attachment id'); }
		return $id;
	}
	/** {@inheritDoc} */
	public function verify(string $userId, int $id, array $file, string $bytes): bool {
		[$attachment, $stored] = $this->services->attachmentService($userId)->getAttachment($userId, $id);
		return $attachment->getId() === $id && $attachment->getFileName() === $file['name']
			&& $attachment->getMimeType() === $file['mime'] && $stored->getSize() === strlen($bytes)
			&& hash_equals(hash('sha256', $bytes), hash('sha256', $stored->getContent()));
	}
	/** {@inheritDoc} */
	public function remove(string $userId, int $id): void {
		$this->services->attachmentService($userId)->deleteAttachment($userId, $id);
	}
}
