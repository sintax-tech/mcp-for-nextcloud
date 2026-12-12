<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Creation;

use OCA\Mcp\Modules\Files\Checkout\CheckoutService;
use OCA\Mcp\Modules\Files\Presentation\CreationMessages;
use OCA\Mcp\Platform\FileAccess\NodeAccess;

/**
 * Plans files_upload_base64 without any effect: no name resolution beyond the inspection, no write. The payload is
 * still decoded and checked here, so an invalid base64 string or an oversized file is refused already in the plan,
 * before anything is written. The plan shows the new file, its folder, the decoded size and the limit.
 */
final class UploadBase64Preview {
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
	 * @return array<string, mixed> the read-only plan
	 */
	public function plan(#[\SensitiveParameter] array $arguments, string $userId): array {
		$limit = $this->checkout->maxBytes();
		[$bytes, $size] = Base64Payload::decode((string)$arguments['content_base64'], $limit);
		$target = NodeAccess::run(fn (): array => $this->destination->inspect($userId, (string)$arguments['path']));
		$cut = (int)strrpos($target['path'], '/');
		return [
			'action' => 'files_upload_base64',
			'path' => $target['path'],
			'name' => substr($target['path'], $cut + 1),
			'folder' => $cut === 0 ? '/' : substr($target['path'], 0, $cut),
			'size' => $size,
			'sha256' => hash('sha256', $bytes),
			'maxBytes' => $limit,
			'access' => $target['access'],
			'shared' => $target['shared'],
			'requiresSharedConfirmation' => $target['requiresSharedConfirmation'],
			'recoverable' => true,
			'consequence' => CreationMessages::planNewFileConsequence(),
			'message' => CreationMessages::planUploadBase64(),
		];
	}
}
