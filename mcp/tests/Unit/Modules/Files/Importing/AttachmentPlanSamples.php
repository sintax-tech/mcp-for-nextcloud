<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files\Importing;

/**
 * Sample plans of the attachment tools for the Files readability contract, whose wiring has no attachment origin; the
 * flow tests keep their keys equal to the real plans' keys.
 */
final class AttachmentPlanSamples {
	/** Static samples only. */
	private function __construct() {
	}

	/** @return array<string, mixed> a plan of files_import_attachment */
	public static function import(): array {
		return ['action' => 'files_import_attachment', 'path' => '/Documentos/Contract.pdf', 'name' => 'Contract.pdf', 'folder' => '/Documentos',
			'attachment' => ['host' => 'files.oaiusercontent.com', 'fileName' => 'Contract.pdf', 'mimeType' => 'application/pdf'],
			'maxBytes' => 20 * 1024 * 1024, 'access' => ['scope' => 'personal'], 'shared' => [], 'requiresSharedConfirmation' => false,
			'recoverable' => true, 'downloadsAfterConfirmation' => true, 'consequence' => 'consequence', 'message' => 'message'];
	}

	/** @return array<string, mixed> a plan of files_replace_with_attachment */
	public static function replace(): array {
		return ['action' => 'files_replace_with_attachment', 'path' => '/Documentos/Contract.pdf', 'access' => ['scope' => 'personal'], 'shared' => [],
			'requiresSharedConfirmation' => false, 'replaces' => ['path' => '/Documentos/Contract.pdf', 'fileId' => 7, 'size' => 11, 'etag' => 'e7'],
			'backup' => '/MCP backups/Documentos', 'recoverable' => true, 'backupNote' => 'A copy is kept.',
			'attachment' => ['host' => 'files.oaiusercontent.com', 'fileName' => 'Contract.pdf', 'mimeType' => 'application/pdf'],
			'maxBytes' => 20 * 1024 * 1024, 'downloadsAfterConfirmation' => true, 'message' => 'message'];
	}
}
