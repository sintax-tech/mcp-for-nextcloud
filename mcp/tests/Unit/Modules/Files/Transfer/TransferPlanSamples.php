<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);


namespace OCA\Mcp\Tests\Unit\Modules\Files\Transfer;

/** Sample plans of the base64 tools for the Files readability contract; the flow tests keep their keys equal to the real ones. */
final class TransferPlanSamples {
	/** Static samples only. */
	private function __construct() {
	}

	/** @return array<string, mixed> a plan of files_upload_base64 */
	public static function upload(): array {
		return ['action' => 'files_upload_base64', 'path' => '/Documentos/New.pdf', 'name' => 'New.pdf', 'folder' => '/Documentos',
			'size' => 20, 'detectedType' => 'application/pdf', 'sha256' => str_repeat('a', 64), 'maxBytes' => 524288, 'access' => ['scope' => 'personal'],
			'shared' => [], 'requiresSharedConfirmation' => false, 'recoverable' => true, 'consequence' => 'consequence', 'message' => 'message'];
	}

	/** @return array<string, mixed> a plan of files_replace_base64 */
	public static function replace(): array {
		return ['action' => 'files_replace_base64', 'etag' => 'e7', 'path' => '/Documentos/Contract.pdf', 'access' => ['scope' => 'personal'], 'shared' => [],
			'requiresSharedConfirmation' => false, 'replaces' => ['path' => '/Documentos/Contract.pdf', 'fileId' => 7, 'size' => 11, 'etag' => 'e7'],
			'backup' => '/MCP backups/Documentos', 'recoverable' => true, 'backupNote' => 'A copy is kept.', 'plan_state' => str_repeat('b', 64),
			'size' => 20, 'detectedType' => 'application/pdf', 'sha256' => str_repeat('a', 64), 'maxBytes' => 524288, 'message' => 'message'];
	}
}
