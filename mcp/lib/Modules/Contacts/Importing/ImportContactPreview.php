<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Importing;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/** The plan of `contacts_import_contact`. */
final class ImportContactPreview {
	/** @param ContactImport $imports the checks shared with the confirmed write */
	public function __construct(private ContactImport $imports) {
	}

	/**
	 * @param string $userId authenticated user UID
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @return array<string, mixed> the plan; nothing is written
	 * @throws ToolFailure when the book, the grant, the card, its identity or the ETag refuses the import
	 */
	public function plan(string $userId, array $arguments): array {
		return $this->imports->prepare($userId, $arguments)['plan'];
	}
}
