<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

/** Optional confirmation details for an action whose API or presentation differs from ordinary schema changes. */
interface SchemaActionDetails extends SchemaAction {
	/** @return string Required native capability key. */
	public function capability(): string;

	/** @return string Receipt when readback cannot verify the effect. */
	public function unverifiedMessage(): string;

	/**
	 * @param array<string,mixed> $prepared Revalidated preparation.
	 * @return array{before:array<string,mixed>,after:array<string,mixed>,notes:list<string>} Public plan details.
	 */
	public function planDetails(array $prepared): array;

	/** @param array<string,mixed> $prepared Revalidated preparation. @return array<string,mixed> Additional signed state. */
	public function planState(array $prepared): array;
}
