<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Transfer;

use OCP\Files\IMimeTypeDetector;

/** Describes received bytes in a plan by size, detected type and hash, never by their content. */
final class ReceivedContentPlan {
	/** @param IMimeTypeDetector $types the Nextcloud detector, which reads the type from the bytes */
	public function __construct(private IMimeTypeDetector $types) {
	}

	/**
	 * @param string $bytes the decoded content
	 * @param int $limit largest size accepted, in bytes
	 * @return array{size:int, detectedType:string, sha256:string, maxBytes:int} what the plan shows
	 */
	public function describe(#[\SensitiveParameter] string $bytes, int $limit): array {
		return ['size' => strlen($bytes), 'detectedType' => $this->types->detectString($bytes),
			'sha256' => hash('sha256', $bytes), 'maxBytes' => $limit];
	}
}
