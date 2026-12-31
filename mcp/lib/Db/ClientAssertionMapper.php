<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Stores digests of used assertion IDs, shared by all PHP workers and nodes. */
final class ClientAssertionMapper {
	public const TABLE = 'mcp_oauth_assertions';

	/** @param IDBConnection $db Connection shared with the policy transaction. */
	public function __construct(private IDBConnection $db) {}

	/**
	 * @param string $digest Digest of the client ID and assertion ID.
	 * @param int $expires Assertion expiry.
	 * @param int $now Current time under the policy mutex.
	 * @return bool Whether the ID was recorded.
	 */
	public function claim(string $digest, int $expires, int $now): bool {
		if (!$this->db->inTransaction()) {
			throw new \LogicException('Assertion claims require the policy transaction');
		}
		if ($expires <= $now) {
			return false;
		}
		$this->purgeExpired($now);
		$read = $this->db->getQueryBuilder();
		$result = $read->select('assertion_key')->from(self::TABLE)
			->where($read->expr()->eq('assertion_key', $read->createNamedParameter($digest)))->executeQuery();
		try {
			if ($result->fetch() !== false) {
				return false;
			}
		} finally {
			$result->closeCursor();
		}
		$insert = $this->db->getQueryBuilder();
		return $insert->insert(self::TABLE)
			->setValue('assertion_key', $insert->createNamedParameter($digest))
			->setValue('expires_at', $insert->createNamedParameter($expires, IQueryBuilder::PARAM_INT))
			->executeStatement() === 1;
	}

	/**
	 * @param int $now Current Unix time.
	 * @return void
	 */
	public function purgeExpired(int $now): void {
		$purge = $this->db->getQueryBuilder();
		$purge->delete(self::TABLE)
			->where($purge->expr()->lte('expires_at', $purge->createNamedParameter($now, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}
}
