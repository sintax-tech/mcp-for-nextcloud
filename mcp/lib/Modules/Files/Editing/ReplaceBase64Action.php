<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Editing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Files\Checkout\CheckoutService;
use OCA\Mcp\Modules\Files\Creation\Base64Payload;
use OCA\Mcp\Modules\Files\Presentation\EditingMessages;
use OCA\Mcp\Platform\FileAccess\NodeAccess;

/**
 * Runs files_replace_base64 once confirmed, through the protected replacement of Files: the payload is decoded and
 * its size checked against the checkout limit before anything is written, the file is inspected again as it is now
 * (the ETag of the plan must still match), confirm_shared is asked, and only then the pre-write copy, the single
 * in-place write and the read-back run. The file keeps its id, so the native versioning records the previous
 * content as a version.
 */
final class ReplaceBase64Action {
	/**
	 * @param ProtectedFileReplacement $replacement the protected replacement of Files
	 * @param CheckoutService $checkout the upload limit of the installation
	 */
	public function __construct(
		private ProtectedFileReplacement $replacement,
		private CheckoutService $checkout,
	) {
	}

	/**
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @param string $userId authenticated caller
	 * @return array<string, mixed> the read-back receipt, or the shared-write confirmation
	 */
	public function handle(#[\SensitiveParameter] array $arguments, string $userId): array {
		$limit = $this->checkout->maxBytes();
		[$bytes] = Base64Payload::decode((string)$arguments['content_base64'], $limit);
		$path = (string)$arguments['path'];
		$etag = (string)($arguments['etag'] ?? '');
		if ($etag === '') {
			throw new ToolFailure(EditingMessages::replaceEtagRequired());
		}
		$shared = ($arguments['confirm_shared'] ?? false) === true;
		return NodeAccess::run(function () use ($bytes, $limit, $userId, $path, $etag, $shared): array {
			$file = $this->replacement->inspect($userId, $path, $etag)['replaces'];
			$receipt = $this->replacement->replace($userId, $file['path'], $bytes, $shared, $file['fileId'], $file['etag']);
			return ToolResult::json($receipt + (isset($receipt['outcome']) ? ['maxBytes' => $limit] : []));
		});
	}
}
