<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Modules\Mail\MailAttachmentCopies;

/** Copies bytes exactly as Mail's handleCloudAttachment does, through addFileFromString and native appdata. */
final class MailLocalAttachmentCopies implements MailAttachmentCopies {
	/** @param MailServices $services Enabled native Mail services. */
	public function __construct(private MailServices $services) {}
	/** {@inheritDoc} */
	public function create(string $userId, array $file, string $bytes): int {
		$service = $this->services->attachmentService($userId);
		$names = array_map(static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
			(new \ReflectionMethod($service, 'addFileFromString'))->getParameters());
		$base = ['userId', 'name', 'mime', 'fileContents'];
		$arguments = [$userId, $file['name'], $file['mime'], $bytes];
		if ($names === [...$base, 'contentId', 'disposition']) {
			$arguments = [...$arguments, null, 'attachment'];
		} elseif ($names !== $base) {
			throw new \RuntimeException('Unsupported native attachment copy signature');
		}
		$copy = $service->addFileFromString(...$arguments);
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
