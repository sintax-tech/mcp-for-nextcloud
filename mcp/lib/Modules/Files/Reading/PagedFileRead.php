<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reading;

use OCA\Mcp\Platform\FileAccess\DownloadPermission;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Extraction\TextExtractor;
use OCA\Mcp\Modules\Files\Extraction\ToolTextContent;
use OCA\Mcp\Modules\Files\Images\OcrSupport;
use OCA\Mcp\Modules\Files\Presentation\ReadingMessages;
use OCP\Files\File;
use OCP\Files\Folder;

/** Reads one UTF-8 text page bound to the observed revision of an admitted file. */
final class PagedFileRead {
	/**
	 * @param ReadableFile $readable rechecks the caller's access before returning text
	 * @param ToolTextContent $extractor reads within the administrator's byte ceiling
	 * @param FileTextResult $texts renders the content and continuation metadata
	 */
	public function __construct(
		private ReadableFile $readable,
		private ToolTextContent $extractor,
		private FileTextResult $texts,
	) {
	}

	/**
	 * @param Folder $root actor folder used to resolve the path again after extraction
	 * @param File $file admitted native file
	 * @param array{path:string,etag:string,size:int,mime:string,access:array<string,mixed>} $meta source metadata
	 * @param array{path:string,offset?:int,limit?:int,expected_etag?:string} $arguments validated page arguments
	 * @return array{content:list<array{type:string,text:string}>, structuredContent:array<string,mixed>} one text block and page metadata
	 * @throws ToolFailure when access, revision, size or text admission cannot be verified
	 */
	public function read(Folder $root, File $file, array $meta, array $arguments): array {
		$offset = $arguments['offset'] ?? 0;
		$expected = $arguments['expected_etag'] ?? null;
		if ($offset > 0 && $expected === null) {
			throw new ToolFailure(ReadingMessages::pageNeedsEtag());
		}
		if ($meta['etag'] === '') {
			throw new ToolFailure(ReadingMessages::pageNeedsRevision());
		}
		$before = self::state($file);
		if (($expected !== null && $expected !== $meta['etag'])
			|| $before['etag'] !== $meta['etag'] || $before['size'] !== $meta['size']) {
			throw new ToolFailure(ReadingMessages::pageRevisionChanged());
		}
		if (!TextExtractor::isText($file) || OcrSupport::canLackText($file->getName(), $meta['mime'])) {
			throw new ToolFailure(ReadingMessages::pageNeedsText());
		}
		$extracted = $this->extractor->read($file);
		$fresh = $this->readable->fresh($root, $meta['path']);
		DownloadPermission::assertAllowed($fresh);
		if (self::state($fresh) !== $before) {
			throw new ToolFailure(ReadingMessages::pageRevisionChanged());
		}
		if ($extracted['extraction_method'] !== 'plain_text' || !$extracted['lossless']) {
			throw new ToolFailure(ReadingMessages::pageNeedsText());
		}
		if (strlen($extracted['text']) !== $before['size']) {
			throw new ToolFailure(ReadingMessages::pageSizeMismatch());
		}
		return $this->texts->renderPage($extracted['text'], $meta + array_diff_key($extracted, ['text' => true]),
			$offset, $arguments['limit'] ?? TextExtractor::MAX_CHARS);
	}

	/**
	 * @param File $file admitted native file
	 * @return array{id:int,etag:string,mtime:int,size:int} observed revision state
	 */
	private static function state(File $file): array {
		return ['id' => (int)$file->getId(), 'etag' => (string)$file->getEtag(), 'mtime' => (int)$file->getMTime(), 'size' => (int)$file->getSize()];
	}
}
