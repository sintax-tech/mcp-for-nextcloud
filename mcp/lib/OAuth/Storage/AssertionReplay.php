<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: 2026 Damian Nowak <spam@nowaker.net>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\OAuth\Storage;

use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Single use of private_key_jwt client assertions (RFC 7523 §3, item 7): the `jti` of every accepted assertion is kept
 * for as long as the assertion could still be accepted, keyed by a hash of its client and identifier. The primary key makes the first use win
 * on every database, also between concurrent requests; a memory cache would forget nothing on an installation without
 * one. Runs outside the policy writer's transaction, before the grant is looked at.
 */
class AssertionReplay {
	public const TABLE = 'mcp_oauth_assertions';

	/** @param IDBConnection $db Nextcloud database connection */
	public function __construct(private IDBConnection $db) {}

	/**
	 * Records one use and purges the identifiers whose assertions have expired.
	 *
	 * @param string $clientId the authenticated client
	 * @param string $jti the assertion's `jti`
	 * @param int $expiresAt the first second the assertion is refused as expired (ClientAssertionVerifier::acceptedUntil(),
	 *     clock skew included); the record is kept until then
	 * @param int $now current time
	 * @return bool true for the first use, false when the same client already used this identifier
	 * @throws Exception when the database fails for another reason
	 */
	public function spend(string $clientId, string $jti, int $expiresAt, int $now): bool {
		$purge = $this->db->getQueryBuilder();
		$purge->delete(self::TABLE)->where($purge->expr()->lt('expires_at', $purge->createNamedParameter($now, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->insert(self::TABLE)
			->setValue('jti_hash', $qb->createNamedParameter(hash('sha256', $clientId . "\n" . $jti)))
			->setValue('expires_at', $qb->createNamedParameter($expiresAt, IQueryBuilder::PARAM_INT));
		try {
			$qb->executeStatement();
		} catch (Exception $e) {
			if ($e->getReason() !== Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			return false;
		}
		return true;
	}
}
