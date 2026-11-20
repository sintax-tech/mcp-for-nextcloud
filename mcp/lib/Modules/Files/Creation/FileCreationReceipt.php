<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files\Creation;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Presentation\CreationMessages;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Platform\Logging\ExceptionDetails;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use Psr\Log\LoggerInterface;
use Throwable;

/** Reports a completed new-file write without mistaking unreadable receipt metadata for a failed creation. */
final class FileCreationReceipt {
	/**
	 * @param NodeAccessInfo $access Native ownership metadata after creation.
	 * @param FilesAccessGuard $visibility Current scope and exclusion tags.
	 * @param LoggerInterface $logger Privacy-safe exception identity.
	 */
	public function __construct(private NodeAccessInfo $access, private FilesAccessGuard $visibility, private LoggerInterface $logger) {
	}

	/**
	 * @param array{path:string,name:string,folderPath:string,folder:Folder} $target Authorized creation target.
	 * @param File $file The file returned by the completed native write.
	 * @param string $userId Authenticated actor.
	 * @return array{path:string,size:int,etag:string,fileId:int,access:array<string,mixed>} Read-back metadata.
	 * @throws ToolFailure Safe native refusal, or an unconfirmed receipt after a completed write.
	 * @throws PolicyUnavailable When the actor's Files scope cannot be read.
	 */
	public function read(array $target, File $file, string $userId): array {
		try {
			return NodeAccess::run(function () use ($target, $file, $userId): array {
				try {
					$file = NodeAccess::requireFile($target['folder']->get($target['name']));
				} catch (NotFoundException) {
					// Preserve the original fallback when only the folder lookup lost the node just written.
				}
				$this->visibility->assertVisible($file);
				return ['path' => $target['path'], 'size' => (int)$file->getSize(), 'etag' => (string)$file->getEtag(),
					'fileId' => (int)$file->getId(), 'access' => $this->access->describe($file, $userId)];
			});
		} catch (PolicyUnavailable|ToolFailure $e) {
			throw $e;
		} catch (Throwable $e) {
			try {
				$this->visibility->clearCache();
				$visible = $this->visibility->isVisible($file);
			} catch (PolicyUnavailable $unavailable) {
				throw $unavailable;
			} catch (Throwable) {
				$visible = false;
			}
			if (!$visible) {
				throw new ToolFailure(CommonMessages::notFound());
			}
			$this->logger->error('MCP new file receipt failed: {exception_class} (code {exception_code})', [
				'app' => 'mcp', 'exception_class' => $e::class, 'exception_code' => ExceptionDetails::code($e),
			]);
			throw new FileCreationFailure(CreationMessages::writeUnconfirmed(), previous: $e);
		}
	}
}
