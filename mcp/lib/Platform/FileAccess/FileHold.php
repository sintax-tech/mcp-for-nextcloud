<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\FileAccess;

use Closure;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/** Keeps an approved file as it is while another application reads it by its path. */
interface FileHold {
	/**
	 * Nobody can write to the file through Nextcloud while the work runs. The storage itself can still change it, so the
	 * file is compared again afterwards.
	 *
	 * @template T
	 * @param string $userId Actor.
	 * @param array<string, mixed> $snapshot Metadata of the approved file, as {@see AttachmentFiles::inspect()} gave it.
	 * @param Closure(): T $work What reads the file.
	 * @return array{result:T, unchanged:bool} The answer of the work, and whether the file is still the approved one.
	 * @throws ToolFailure When the file is busy, is no longer the approved one or may not be read; the work did not run.
	 */
	public function while(string $userId, array $snapshot, Closure $work): array;
}
