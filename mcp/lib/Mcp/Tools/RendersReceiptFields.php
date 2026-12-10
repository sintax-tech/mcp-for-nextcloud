<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Tools;

/** Supplies domain-specific display values from the JSON already present in a textual write receipt. */
interface RendersReceiptFields {
	/**
	 * @param array<string, mixed> $receipt the decoded textual receipt
	 * @return list<array{label:string, text:string}> localized labels and Markdown-safe values
	 */
	public function renderReceiptFields(array $receipt): array;
}
