<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Files;

/** Fresh-process native oracle invoked only after the first received-share assertion fails. */
final class FavoriteShareDiagnostics {
	/** @param string $share Native full share id. @param string $owner Owner UID. @param string $recipient Recipient UID. @param string $path Owner-relative source. @return string Read-only share/mount/guard evidence; never used as a retry. */
	public static function describe(string $share, string $owner, string $recipient, string $path): string {
		$process = proc_open([PHP_BINARY, '-d', 'memory_limit=512M', __DIR__ . '/favorite-share-probe.php', $share, $owner, $recipient, $path],
			[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		if (!is_resource($process)) { return 'native probe could not start'; }
		fclose($pipes[0]); $stdout = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]);
		fclose($pipes[1]); fclose($pipes[2]); $status = proc_close($process);
		return 'native share probe exit=' . $status . ': ' . trim($stdout) . ($stderr === '' ? '' : ' stderr: ' . trim($stderr));
	}
}
