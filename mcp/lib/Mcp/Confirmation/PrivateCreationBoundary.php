<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Confirmation;

/** Files validates and locks a private, existing parent while the normal tool performs the write. */
interface PrivateCreationBoundary {
	/**
	 * @param string $actor authenticated user
	 * @param string $path normalized path to create
	 * @param callable(): ?array<string,mixed> $effect gate approval and normal write
	 * @return ?array<string,mixed> write result, or null to require confirmation
	 */
	public function run(string $actor, string $path, callable $effect): ?array;
}
