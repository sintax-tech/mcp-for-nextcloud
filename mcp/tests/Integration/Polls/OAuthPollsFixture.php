<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Polls;

/** Fresh native Polls actor, restricted to disposable OAuth owners; its output excludes share tokens and URLs. */
final class OAuthPollsFixture {
	/** Static process client. */
	private function __construct() {
	}

	/** @param string $uid Disposable owner. @param string $action seed/snapshot/cleanup. @return array<string,mixed> Native IDs/rows, never a product gateway's projection. */
	public static function run(string $uid, string $action): array {
		$process = proc_open([PHP_BINARY, __DIR__ . '/polls-oauth-actor.php', $uid, $action],
			[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		if (!is_resource($process)) { throw new \RuntimeException('Cannot start native OAuth Polls fixture'); }
		fclose($pipes[0]);
		$out = stream_get_contents($pipes[1]);
		$error = stream_get_contents($pipes[2]);
		fclose($pipes[1]); fclose($pipes[2]);
		$status = proc_close($process);
		if ($status !== 0) { throw new \RuntimeException('Native OAuth Polls fixture failed (' . $status . '): ' . $error); }
		try { return json_decode($out, true, flags: JSON_THROW_ON_ERROR); }
		catch (\JsonException) { throw new \RuntimeException('Native OAuth Polls fixture returned invalid JSON'); }
	}
}
