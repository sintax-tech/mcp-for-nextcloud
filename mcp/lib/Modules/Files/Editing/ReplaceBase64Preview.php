<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Editing;

use OCA\Mcp\Modules\Files\Checkout\CheckoutService;
use OCA\Mcp\Modules\Files\Creation\Base64Payload;
use OCA\Mcp\Modules\Files\Presentation\EditingMessages;
use OCA\Mcp\Platform\FileAccess\NodeAccess;

/**
 * Plans files_replace_base64 without any effect: no copy, no write. The payload is still decoded and checked here,
 * so an invalid base64 string or an oversized file is refused already in the plan. The plan shows the file that
 * would be replaced (path, id, size, ETag), the pre-write copy, the decoded size and the limit.
 */
final class ReplaceBase64Preview {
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
	 * @return array<string, mixed> the read-only plan
	 */
	public function plan(#[\SensitiveParameter] array $arguments, string $userId): array {
		$limit = $this->checkout->maxBytes();
		[$bytes, $size] = Base64Payload::decode((string)$arguments['content_base64'], $limit);
		$file = NodeAccess::run(fn (): array => $this->replacement->inspect($userId, (string)$arguments['path'], isset($arguments['etag']) ? (string)$arguments['etag'] : null));
		return ['action' => 'files_replace_base64'] + $file + [
			'size' => $size,
			'sha256' => hash('sha256', $bytes),
			'maxBytes' => $limit,
			'message' => EditingMessages::planReplaceBase64(),
		];
	}
}
