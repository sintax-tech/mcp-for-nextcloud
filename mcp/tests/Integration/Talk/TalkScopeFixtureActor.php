<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Talk;

/** One native fixture request per process: filesystem mounts and participant IDs never outlive an HTTP mutation. */
final class TalkScopeFixtureActor {
	/** Static process boundary only. */
	private function __construct() {}
	/** @param string $uid Owned synthetic actor. @param string $action Native fixture operation. @param array<string,mixed> $input Owned resources. @return array<string,mixed> Measured native result, never MCP output. */
	public static function run(string $uid, string $action, array $input): array {
		$process = proc_open([PHP_BINARY, __DIR__ . '/talk-scope-actor.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		if (!is_resource($process)) { throw new \RuntimeException('Cannot start native Talk fixture actor'); }
		fwrite($pipes[0], json_encode([$uid, $action, $input], JSON_THROW_ON_ERROR)); fclose($pipes[0]);
		$out = stream_get_contents($pipes[1]); $stderr = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
		$status = proc_close($process);
		$result = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
		if ($status !== 0 || ($result['ok'] ?? false) !== true) {
			throw new \RuntimeException('Native Talk fixture actor failed: ' . ($result['error'] ?? 'invalid result') . '; stderr digest=' . hash('sha256', $stderr));
		}
		return $result['result'];
	}
}
