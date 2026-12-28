<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reading;

use OCA\Mcp\Platform\FileAccess\DownloadPermission;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Platform\FileAccess\PathGuard;
use OCP\Files\Folder;
use OCA\Mcp\Modules\Files\Extraction\ToolTextContent;
use OCA\Mcp\Modules\Files\FilesCallContext;
use OCA\Mcp\Modules\Files\Images\OcrSupport;

/** Runs the operation that reads visible file text with metadata and optional OCR inside the actor view. */
final class ReadFileHandler implements FileTextListing {
	/**
	 * @param FilesCallContext $context actor-root admission and node-access mapping
	 * @param ReadableFile $readable visible file resolver
	 * @param NodeAccessInfo $accessInfo node access metadata formatter
	 * @param ToolTextContent $extractor document text extractor
	 * @param OcrSupport $ocr image text extraction support
	 * @param FileTextResult $texts text and metadata response formatter
	 * @param PagedFileRead $pages revision-bound plain-text reader
	 */
	public function __construct(
		private FilesCallContext $context,
		private ReadableFile $readable,
		private NodeAccessInfo $accessInfo,
		private ToolTextContent $extractor,
		private OcrSupport $ocr,
		private FileTextResult $texts,
		private PagedFileRead $pages,
	) {
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param string $userId authenticated caller
	 * @return array<string,mixed> unchanged tool result
	 */
	public function handle(array $arguments, string $userId): array {
		return $this->context->run($userId, fn (Folder $root): array => $this->read($root, $userId, $arguments));
	}

	/**
	 * The sole text block contains file text. Source, access and truncation remain structured metadata.
	 *
	 * @return array{content:list<array{type:string, text:string}>, structuredContent:array<string,mixed>}
	 * @param Folder $root actor folder used to resolve relative paths
	 * @param string $userId authenticated actor identifier
	 * @param array<string,mixed> $arguments validated path and optional page arguments
	 */
	private function read(Folder $root, string $userId, array $arguments): array {
		$path = PathGuard::normalize($arguments['path']);
		$file = $this->readable->get($root, $path);
		DownloadPermission::assertAllowed($file);
		$meta = ['path' => $path, 'etag' => (string)$file->getEtag(), 'size' => (int)$file->getSize(),
			'mime' => (string)$file->getMimetype(), 'access' => $this->accessInfo->describe($file, $userId)];
		if (isset($arguments['offset']) || isset($arguments['limit']) || isset($arguments['expected_etag'])) {
			return $this->pages->read($root, $file, $meta, $arguments);
		}
		$scannable = OcrSupport::canLackText($file->getName(), (string)$file->getMimetype());
		$isImage = $scannable && str_starts_with(strtolower((string)$file->getMimetype()), 'image/');
		$extracted = $isImage ? ['text' => '', 'extraction_method' => 'ocr', 'lossless' => false, 'lossless_reason' => 'no_text_layer'] : $this->extractor->read($file);
		DownloadPermission::assertAllowed($this->readable->fresh($root, $path));
		$text = $extracted['text'];
		$meta += array_diff_key($extracted, ['text' => true]);
		if ($scannable && trim($text) === '' && !isset($extracted['notice'])) {
			$notice = $this->ocr->noTextNotice();
			return $this->texts->render('', array_replace($meta, ['text_layer' => false, 'ocr_active' => $this->ocr->isActive(), 'notice' => $notice, 'lossless' => false, 'lossless_reason' => 'no_text_layer']));
		}
		return $this->texts->render(
			$text,
			$meta,
		);
	}
}
