<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Talk;

use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Server;

/** Owned native Talk setup/cleanup plus read-only SQL observations; never an MCP gateway or credential issuer. */
final class OAuthTalkFixture {
	/** Static fixture operations only. */
	private function __construct() {
	}

	/** @param string $uid Disposable owner. @param string $action seed/cleanup. @param array<string,mixed> $arguments Owned actors. @return array<string,mixed> Native fixture result; each mutation runs in its owner's fresh request. */
	public static function run(string $uid, string $action, array $arguments = []): array {
		$process = proc_open([PHP_BINARY, __DIR__ . '/talk-oauth-actor.php', $uid, $action],
			[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		if (!is_resource($process)) { throw new \RuntimeException('Cannot start native OAuth Talk fixture'); }
		fwrite($pipes[0], json_encode($arguments, JSON_THROW_ON_ERROR)); fclose($pipes[0]);
		$out = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]);
		fclose($pipes[1]); fclose($pipes[2]);
		$status = proc_close($process);
		if ($status !== 0) { throw new \RuntimeException('Native OAuth Talk fixture failed (' . $status . '): ' . $error); }
		try { return json_decode($out, true, flags: JSON_THROW_ON_ERROR); }
		catch (\JsonException) { throw new \RuntimeException('Native OAuth Talk fixture returned invalid JSON'); }
	}

	/** @return array<string,array{rows:int,digest:string}> All Talk, comment/read-marker, native share and notification records, hashed so failed comparisons expose no tokens. */
	public static function snapshot(): array {
		$db = Server::get(IDBConnection::class);
		$prefix = Server::get(IConfig::class)->getSystemValueString('dbtableprefix', 'oc_');
		$out = [];
		foreach ($db->createSchema()->getTables() as $table) {
			$name = substr($table->getName(), strlen($prefix));
			if (!str_starts_with($name, 'talk_') && !str_starts_with($name, 'comments') && !in_array($name, ['share', 'notifications'], true)) { continue; }
			$rows = array_map(static function (array $row): string { ksort($row); return json_encode($row, JSON_THROW_ON_ERROR); }, self::rows($name));
			sort($rows);
			$out[$name] = ['rows' => count($rows), 'digest' => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR))];
		}
		if (!isset($out['talk_rooms'], $out['talk_attendees'], $out['comments'])) { throw new \RuntimeException('The pinned Talk schema must exist'); }
		ksort($out);
		return $out;
	}

	/** @param string $token Native room token retained only in memory. @return list<array<string,mixed>> Native comments, ordered by ID; callers assert only expected synthetic fields. */
	public static function messages(string $token): array {
		$rooms = self::rows('talk_rooms', 'token', $token);
		$id = (string)($rooms[0]['id'] ?? 0);
		return array_values(array_filter(self::rows('comments', 'object_id', $id), static fn (array $row): bool => $row['object_type'] === 'chat'));
	}

	/** @param string $token Known native room. @return list<array<string,mixed>> Native attendee rows, not a MCP receipt's participant list. */
	public static function attendees(string $token): array {
		$rooms = self::rows('talk_rooms', 'token', $token);
		return self::rows('talk_attendees', 'room_id', (int)($rooms[0]['id'] ?? 0));
	}

	/** @param list<string> $owners Fresh owners of this scene. @return list<array<string,mixed>> Rooms in their unique name namespaces or a one-to-one containing exactly this owned user pair. */
	public static function ownedRooms(array $owners): array {
		foreach ($owners as $uid) { if (preg_match('/^mcp-it-gen-[a-f0-9]{12}$/D', $uid) !== 1) { throw new \RuntimeException('Not an owned Talk fixture user'); } }
		return array_values(array_filter(self::rows('talk_rooms'), static function (array $room) use ($owners): bool {
			foreach ($owners as $uid) { if (str_starts_with((string)$room['name'], 'Q3 ' . $uid . ' ')) { return true; } }
			if ((int)$room['type'] !== \OCA\Talk\Room::TYPE_ONE_TO_ONE) { return false; }
			$attendees = self::rows('talk_attendees', 'room_id', (int)$room['id']);
			return count($attendees) === 2 && count(array_unique(array_column($attendees, 'actor_id'))) === 2
				&& array_diff(array_column($attendees, 'actor_id'), $owners) === []
				&& array_unique(array_column($attendees, 'actor_type')) === ['users'];
		}));
	}

	/** @param string $table Native fixture table. @param string|null $column Optional predicate column. @param int|string|null $value Native identifier. @return list<array<string,mixed>> Stable read-only result; no SQL mutations. */
	public static function rows(string $table, ?string $column = null, int|string|null $value = null): array {
		$query = Server::get(IDBConnection::class)->getQueryBuilder();
		$query->select('*')->from($table);
		if ($column !== null) { $query->where($query->expr()->eq($column, $query->createNamedParameter($value))); }
		// Notifications and share tables do not all have an id column on every supported schema; sort in memory instead.
		$result = $query->executeQuery();
		try { $rows = $result->fetchAllAssociative(); }
		finally { $result->closeCursor(); }
		usort($rows, static fn (array $a, array $b): int => isset($a['id'], $b['id']) ? (int)$a['id'] <=> (int)$b['id'] : strcmp(json_encode($a), json_encode($b)));
		return $rows;
	}
}
