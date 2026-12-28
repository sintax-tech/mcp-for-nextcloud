<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reading;

use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Platform\FileAccess\PathGuard;
use OCP\Files\Folder;
use OCA\Mcp\Modules\Files\Extraction\ToolTextContent;
use OCA\Mcp\Modules\Files\FilesCallContext;
use OCA\Mcp\Modules\Files\Images\OcrSupport;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Extraction\TextExtractor;
use OCA\Mcp\Modules\Files\Presentation\ReadingMessages;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCP\Files\File;

/** Runs the operation that reads visible file text with metadata and optional OCR inside the actor view. */
final class ReadFileHandler implements FileTextListing {
	/**
	 * @param FilesCallContext $context actor-root admission and node-access mapping
	 * @param ReadableFile $readable visible file resolver
	 * @param NodeAccessInfo $accessInfo node access metadata formatter
	 * @param ToolTextContent $extractor document text extractor
	 * @param OcrSupport $ocr image text extraction support
	 * @param FileTextResult $texts text and metadata response formatter
	 */
	public function __construct(
		private FilesCallContext $context,
		private ReadableFile $readable,
		private NodeAccessInfo $accessInfo,
		private ToolTextContent $extractor,
		private OcrSupport $ocr,
		private FileTextResult $texts,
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
		$meta = ['path' => $path, 'etag' => (string)$file->getEtag(), 'size' => (int)$file->getSize(),
			'mime' => (string)$file->getMimetype(), 'access' => $this->accessInfo->describe($file, $userId)];
		$paged = isset($arguments['offset']) || isset($arguments['limit']) || isset($arguments['expected_etag']);
		$offset = $arguments['offset'] ?? 0;
		$expected = $arguments['expected_etag'] ?? null;
		if ($offset > 0 && $expected === null) {
			throw new ToolFailure(ReadingMessages::pageNeedsEtag());
		}
		if ($paged && $meta['etag'] === '') {
			throw new ToolFailure(ReadingMessages::pageNeedsRevision());
		}
		if ($expected !== null && $expected !== $meta['etag']) {
			throw new ToolFailure(CommonMessages::conflict());
		}
		$before = $paged ? self::state($file) : null;
		if ($paged && !TextExtractor::isText($file)) {
			throw new ToolFailure(ReadingMessages::pageNeedsText());
		}
		$scannable = OcrSupport::canLackText($file->getName(), (string)$file->getMimetype());
		$isImage = $scannable && str_starts_with(strtolower((string)$file->getMimetype()), 'image/');
		$extracted = $isImage ? ['text' => '', 'extraction_method' => 'ocr', 'lossless' => false, 'lossless_reason' => 'no_text_layer'] : $this->extractor->read($file);
		$text = $extracted['text'];
		if ($paged) {
			if (self::state($this->readable->fresh($root, $path)) !== $before
				|| $before['etag'] !== $meta['etag'] || $before['size'] !== $meta['size']) {
				throw new ToolFailure(CommonMessages::conflict());
			}
			if ($extracted['extraction_method'] !== 'plain_text' || !$extracted['lossless']) {
				throw new ToolFailure(ReadingMessages::pageNeedsText());
			}
			if (strlen($text) !== $before['size']) {
				throw new ToolFailure(CommonMessages::conflict());
			}
			return $this->texts->renderPage($text, $meta + array_diff_key($extracted, ['text' => true]), $offset, $arguments['limit'] ?? TextExtractor::MAX_CHARS);
		}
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
	/**
	 * @param File $file admitted native file
	 * @return array{id:int,etag:string,mtime:int,size:int} observed revision state
	 */
	private static function state(File $file): array {
		return ['id' => (int)$file->getId(), 'etag' => (string)$file->getEtag(), 'mtime' => (int)$file->getMTime(), 'size' => (int)$file->getSize()];
	}
}
