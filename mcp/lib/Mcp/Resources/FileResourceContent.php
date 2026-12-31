<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Resources;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\FileAccess\BinaryResourceMessages;
use OCA\Mcp\Platform\FileAccess\DownloadPermission;
use OCA\Mcp\Mcp\Tools\Results\DocumentDisplay;
use OCA\Mcp\Platform\Text\VisibleText;
use OCP\Files\File;

/** Encodes the downloaded content of an admitted Files resource. */
final class FileResourceContent {
	/**
	 * @param File $node Readable node reached through the actor's mount.
	 * @param FileTextResource $extractor Bounded text extractor.
	 * @param string $uri Requested resource URI.
	 * @param string $path Normalized actor-relative path.
	 * @return array{contents:list<array<string, mixed>>} Extracted text or binary resource.
	 * @throws ToolFailure When download is refused or the binary exceeds the limit.
	 */
	public static function read(File $node, FileTextResource $extractor, string $uri, string $path): array {
		DownloadPermission::assertAllowed($node);
		$mime = (string)$node->getMimetype();
		$name = $node->getName();

		if ($extractor->canExtract($name, $mime)) {
			$content = $extractor->readContent($node, ResourceRegistry::MAX_TEXT_CHARS);
			DownloadPermission::assertAllowed($node);
			$display = DocumentDisplay::mark(['text' => $content['text']] + $content['_meta']);
			return [
				'contents' => [
					[
						'uri' => $uri,
						'mimeType' => $extractor->textMime($name, $mime),
						'text' => $display['text'],
						'_meta' => array_diff_key($display, ['text' => true]) + VisibleText::displayPath($path),
					],
				],
			];
		}

		$size = (int)$node->getSize();
		if ($size > ResourceRegistry::MAX_BLOB_BYTES) {
			throw new ToolFailure(BinaryResourceMessages::binaryResourceTooLarge(ResourceRegistry::MAX_BLOB_BYTES));
		}
		$bytes = (string)$node->getContent();
		DownloadPermission::assertAllowed($node);
		if (strlen($bytes) > ResourceRegistry::MAX_BLOB_BYTES) {
			throw new ToolFailure(BinaryResourceMessages::binaryResourceTooLarge(ResourceRegistry::MAX_BLOB_BYTES));
		}
		return [
			'contents' => [
				[
					'uri' => $uri,
					'mimeType' => $mime !== '' ? $mime : 'application/octet-stream',
					'blob' => base64_encode($bytes),
				],
			],
		];
	}
}
