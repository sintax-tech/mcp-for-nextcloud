<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Deletion;

/** Delegates the form deletion preview path. */
final class DeleteFormPreview {
	/** @param DeleteFormFlow $flow Owner-only deletion flow. */
	public function __construct(private DeleteFormFlow $flow) {}

	/**
	 * @param array $args Validated deletion arguments.
	 * @param string $actor Authenticated owner.
	 * @return array MCP deletion result.
	 */
	public function preview(array $args, string $actor): array {
		return $this->flow->preview($args, $actor);
	}
}
