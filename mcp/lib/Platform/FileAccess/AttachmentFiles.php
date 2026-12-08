<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Platform\FileAccess;

/** Protected binary Files reads for a caller that copies files into an application. */
interface AttachmentFiles {
	/** @param string $userId Actor. @param list<string> $paths Actor-relative paths. @return list<array<string,mixed>> Authorized metadata snapshots. */
	public function inspect(string $userId, array $paths): array;
	/** @param string $userId Actor. @param list<array<string,mixed>> $snapshots Approved metadata. @param int $limit Aggregate byte budget. @return list<string> Bytes after admission and metadata revalidation. */
	public function contents(string $userId, array $snapshots, int $limit): array;
}
