<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Collectives;

/** Fresh native Collectives actor, restricted to disposable OAuth owners; its output excludes share tokens and URLs; each observation has a new native request. */
final class OAuthCollectivesFixture {
	/** Static process client. */
	private function __construct() {
	}

	/** @param string $uid Disposable owner. @param string $action Native setup/readback/cleanup. @param array<string,mixed> $arguments Owned resource IDs or explicit fixture change. @return array<string,mixed> Native IDs/rows, never a product gateway's projection. */
	public static function run(string $uid, string $action, array $arguments = []): array {
		$process = proc_open([PHP_BINARY, __DIR__ . '/collectives-oauth-actor.php', $uid, $action],
			[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		if (!is_resource($process)) { throw new \RuntimeException('Cannot start native OAuth Collectives fixture'); }
		fwrite($pipes[0], json_encode($arguments, JSON_THROW_ON_ERROR));
		fclose($pipes[0]);
		$out = stream_get_contents($pipes[1]);
		$error = stream_get_contents($pipes[2]);
		fclose($pipes[1]); fclose($pipes[2]);
		$status = proc_close($process);
		if ($status !== 0) { throw new \RuntimeException('Native OAuth Collectives fixture failed (' . $status . '): ' . $error); }
		try { return json_decode($out, true, flags: JSON_THROW_ON_ERROR); }
		catch (\JsonException) { throw new \RuntimeException('Native OAuth Collectives fixture returned invalid JSON'); }
	}
}
