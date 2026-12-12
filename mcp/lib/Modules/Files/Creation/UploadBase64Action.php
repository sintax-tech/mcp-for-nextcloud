<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Creation;

use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Platform\FileAccess\NodeAccess;
use OCA\Mcp\Modules\Files\Checkout\CheckoutService;

/**
 * Runs files_upload_base64 once confirmed: the payload is decoded and its size checked against the checkout limit
 * before anything is written, the destination is inspected as it is now, and only then the new file is written,
 * never over an existing name.
 */
final class UploadBase64Action {
	/**
	 * @param ProtectedFileDestination $destination the protected new-file destination
	 * @param CheckoutService $checkout the upload limit of the installation
	 */
	public function __construct(
		private ProtectedFileDestination $destination,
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
		$shared = ($arguments['confirm_shared'] ?? false) === true;
		return NodeAccess::run(function () use ($bytes, $limit, $userId, $path, $shared): array {
			$target = $this->destination->inspect($userId, $path);
			$receipt = $this->destination->create($userId, $target['path'], $bytes, $shared, $target['folderId']);
			return ToolResult::json($receipt + (isset($receipt['outcome']) ? ['maxBytes' => $limit] : []));
		});
	}
}
