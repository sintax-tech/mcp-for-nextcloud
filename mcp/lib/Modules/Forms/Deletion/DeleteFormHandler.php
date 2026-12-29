<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Deletion;

/** Delegates the form deletion handle path. */
final class DeleteFormHandler {
	/** @param DeleteFormFlow $flow Owner-only deletion flow. */
	public function __construct(private DeleteFormFlow $flow) {}

	/**
	 * @param array $args Validated deletion arguments.
	 * @param string $actor Authenticated owner.
	 * @return array MCP deletion result.
	 */
	public function handle(array $args, string $actor): array {
		return $this->flow->handle($args, $actor);
	}
}
