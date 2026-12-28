<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Integration;

use OCA\Mcp\Platform\FileAccess\DownloadPermission;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Reading\FileTextResult;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Files\Extraction\ToolTextContent;
use OCA\Mcp\Modules\Files\FilesCallContext;
use OCA\Mcp\Modules\Files\Images\OcrSupport;
use OCA\Mcp\Modules\Files\Presentation\ReadingMessages;
use OCA\Mcp\Modules\Files\Presentation\VersionMessages;
use OCA\Mcp\Modules\Files\Extraction\TextExtractor;
use OCA\Mcp\Modules\Files\Integration\VersionTools;
use OCA\Mcp\Platform\FileAccess\PathGuard;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;

/**
 * Backs `files_version_read`: the text of one version that files_versions listed.
 *
 * The versioning check, the lookup of the listed version and the stream come from {@see VersionTools::open()}. This
 * handler reads at most {@see TextExtractor::maxFileBytes()}, closes the stream and answers with the extracted text, or
 * with the OCR notice for a scan or an image without a text layer.
 */
final class ReadVersionHandler {
	/**
	 * @param FilesCallContext $context actor-root admission and node-access mapping
	 * @param VersionTools $versions version listing and content access
	 * @param ReadableFile $readable visible file resolver
	 * @param TextExtractor $extractor Turns the version bytes into text.
	 * @param ToolTextContent $texts byte-preserving text extraction
	 * @param OcrSupport $ocr Notice and state of the OCR for a version without text.
	 */
	public function __construct(
		private FilesCallContext $context,
		private VersionTools $versions,
		private \OCA\Mcp\Modules\Files\Reading\ReadableFile $readable,
		private TextExtractor $extractor,
		private ToolTextContent $texts,
		private OcrSupport $ocr,
	) {
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param string $userId authenticated caller
	 * @return array<string,mixed> unchanged tool result
	 */
	public function handle(array $arguments, string $userId): array {
		return $this->context->run($userId, function (Folder $root) use ($arguments, $userId): array {
			$data = $this->read($this->readable->get($root, $arguments['path']), PathGuard::normalize($arguments['path']), $arguments['version'], $userId);
			return ToolResult::structured($data['text'], $data);
		});
	}

	/**
	 * @param File $file File the version belongs to.
	 * @param string $path Normalized user-relative path of $file.
	 * @param string $revision Version identifier as returned by files_versions_list.
	 * @param string $viewerUid Authenticated user.
	 * @return array{path:string, version:string, size:int, mime:string, text:string, extraction_method:string, lossless:bool, lossless_reason?:string, truncated:bool, returned_characters?:int, total_characters?:int, text_layer?:bool, ocr_active?:bool, notice?:string}
	 * @throws ToolFailure When versioning is off, the version does not exist, cannot be read or is too large.
	 * @throws NotFoundException When files_versions has no stored file for a version other than the current one.
	 */
	public function read(File $file, string $path, string $revision, string $viewerUid): array {
		DownloadPermission::assertAllowed($file);
		[$version, $handle] = $this->versions->open($file, $revision, $viewerUid);
		if (!is_resource($handle)) {
			throw new ToolFailure(VersionMessages::versionUnreadable());
		}
		$limit = $this->extractor->maxFileBytes();
		try {
			$bytes = (string)stream_get_contents($handle, $limit + 1);
		} finally {
			fclose($handle);
		}
		DownloadPermission::assertAllowed($file);
		if (strlen($bytes) > $limit) {
			throw new ToolFailure(ReadingMessages::readTooLarge($limit));
		}
		$mime = $version->getMimeType();
		$name = $version->getSourceFileName() ?: $path;
		$scannable = OcrSupport::canLackText($name, $mime);
		$extracted = $scannable && str_starts_with(strtolower($mime), 'image/')
			? ['text' => '', 'extraction_method' => 'ocr', 'lossless' => false, 'lossless_reason' => 'no_text_layer']
			: $this->texts->fromBytes($bytes, $name, $mime, $limit);
		$text = $extracted['text'];
		if ($scannable && trim($text) === '' && !isset($extracted['notice'])) {
			$notice = $this->ocr->noTextNotice();
			return ['path' => $path, 'version' => $revision, 'size' => strlen($bytes), 'mime' => $mime, 'text' => '', 'extraction_method' => $extracted['extraction_method'],
				'lossless' => false, 'lossless_reason' => 'no_text_layer', 'truncated' => false, 'text_layer' => false, 'ocr_active' => $this->ocr->isActive(), 'notice' => $notice];
		}
		$result = (new FileTextResult())->render($text, [
			'path' => $path,
			'version' => $revision,
			'size' => strlen($bytes),
			'mime' => $mime,
		] + array_diff_key($extracted, ['text' => true]));
		return ['text' => $result['content'][0]['text']] + $result['structuredContent'];
	}
}
