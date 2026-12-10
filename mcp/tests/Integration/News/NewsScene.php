<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\News;

use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Server;
use RuntimeException;

/** Fixture users, seeded IDs, and observational DB snapshots for the pinned Nextcloud News integration cell. */
final class NewsScene {
	/** Primary seeded News owner. */
	public const OWNER = 'mcp-it-news-owner';
	/** Isolated second user with separate News folders, feeds, and items. */
	public const OTHER = 'mcp-it-news-other';
	/** Eligible & connected user without explicit `news.read` grant (proves default denial). */
	public const DENIED = 'mcp-it-news-denied';
	/** All isolated scene users. */
	public const USERS = [self::OWNER, self::OTHER, self::DENIED];

	/** Static helper only. */
	private function __construct() {
	}

	/**
	 * Reads seeded entity IDs written by `ci/news/seed.php`.
	 *
	 * @return array<string, mixed>
	 */
	public static function ids(): array {
		$file = getenv('MCP_IT_NEWS_SCENE');
		if (!is_string($file) || !is_file($file)) {
			throw new RuntimeException('News fixture missing');
		}
		return json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
	}

	/**
	 * Observational database snapshot ONLY for tests, proving News tables remain untouched after MCP calls.
	 *
	 * @return array<string, array{count:int, digest:string}> Table row counts and canonical SHA-256 digests.
	 */
	public static function snapshot(): array {
		$db = Server::get(IDBConnection::class);
		$prefix = Server::get(IConfig::class)->getSystemValueString('dbtableprefix', 'oc_');
		$out = [];
		foreach ($db->createSchema()->getTables() as $table) {
			$name = $table->getName();
			if (str_starts_with($name, $prefix)) {
				$name = substr($name, strlen($prefix));
			}
			if (!str_starts_with($name, 'news_')) {
				continue;
			}
			$rows = $db->getQueryBuilder()->select('*')->from($name)->executeQuery();
			$canonical = [];
			foreach ($rows->fetchAll() as $row) {
				ksort($row);
				$canonical[] = json_encode($row, JSON_THROW_ON_ERROR);
			}
			$rows->closeCursor();
			sort($canonical);
			$out[$name] = [
				'count' => count($canonical),
				'digest' => hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR)),
			];
		}
		ksort($out);
		if (count($out) < 3) {
			throw new RuntimeException('News snapshot did not cover news_folders, news_feeds, and news_items');
		}
		return $out;
	}
}
