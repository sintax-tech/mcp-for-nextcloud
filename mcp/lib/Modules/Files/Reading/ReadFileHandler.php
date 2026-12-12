<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Reading;

use OCA\Mcp\Platform\FileAccess\BinaryResourceMessages;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Platform\FileAccess\PathGuard;
use OCA\Mcp\Mcp\Resources\ResourceRegistry;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCP\Files\File;
use OCP\Files\Folder;
use OCA\Mcp\Modules\Files\Checkout\CheckoutService;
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
	 * @param CheckoutService $checkout the single binary-transfer limit of the installation
	 */
	public function __construct(
		private FilesCallContext $context,
		private ReadableFile $readable,
		private NodeAccessInfo $accessInfo,
		private ToolTextContent $extractor,
		private OcrSupport $ocr,
		private FileTextResult $texts,
		private CheckoutService $checkout,
	) {
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param string $userId authenticated caller
	 * @return array<string,mixed> unchanged tool result
	 */
	public function handle(array $arguments, string $userId): array {
		$asFiles = ($arguments['as_files'] ?? false) === true;
		return $this->context->run($userId, fn (Folder $root): array => $this->read($root, $userId, $arguments['path'], $asFiles));
	}

	/**
	 * The sole text block contains file text. Source, access and truncation remain structured metadata.
	 *
	 * @return array{content:list<array{type:string, text:string}>, structuredContent:array<string,mixed>}
	 * @param Folder $root actor folder used to resolve relative paths
	 * @param string $userId authenticated actor identifier
	 * @param string $path user-relative file path
	 * @param bool $asFiles return the original bytes as an embedded resource instead of extracted text
	 */
	private function read(Folder $root, string $userId, string $path, bool $asFiles): array {
		$path = PathGuard::normalize($path);
		$file = $this->readable->get($root, $path);
		$meta = ['path' => $path, 'etag' => (string)$file->getEtag(), 'size' => (int)$file->getSize(),
			'mime' => (string)$file->getMimetype(), 'access' => $this->accessInfo->describe($file, $userId)];
		if ($asFiles) {
			return $this->binary($file, $meta);
		}
		$scannable = OcrSupport::canLackText($file->getName(), (string)$file->getMimetype());
		$isImage = $scannable && str_starts_with(strtolower((string)$file->getMimetype()), 'image/');
		$extracted = $isImage ? ['text' => '', 'extraction_method' => 'ocr', 'lossless' => false, 'lossless_reason' => 'no_text_layer'] : $this->extractor->read($file);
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

	/**
	 * The original bytes as one embedded resource content block: base64 blob, true MIME type, nc://files URI. The
	 * checkout limit governs the decoded size, so one limit covers every binary transfer.
	 *
	 * @param File $file the readable file
	 * @param array<string,mixed> $meta source path, revision, size, MIME type and access
	 * @return array{content:list<array<string,mixed>>, structuredContent:array<string,mixed>}
	 */
	private function binary(File $file, array $meta): array {
		$limit = $this->checkout->maxBytes();
		if ((int)$file->getSize() > $limit) {
			throw new ToolFailure(BinaryResourceMessages::binaryResourceTooLarge($limit));
		}
		$bytes = (string)$file->getContent();
		if (strlen($bytes) > $limit) {
			throw new ToolFailure(BinaryResourceMessages::binaryResourceTooLarge($limit));
		}
		$mime = (string)$file->getMimetype();
		$uri = ResourceRegistry::FILES_PREFIX . implode('/', array_map('rawurlencode', explode('/', ltrim((string)$meta['path'], '/'))));
		return [
			'content' => [
				[
					'type' => 'resource',
					'resource' => [
						'uri' => $uri,
						'mimeType' => $mime !== '' ? $mime : 'application/octet-stream',
						'blob' => base64_encode($bytes),
					],
				],
			],
			'structuredContent' => $meta + ['encoding' => 'base64', 'maxBytes' => $limit],
		];
	}
}
