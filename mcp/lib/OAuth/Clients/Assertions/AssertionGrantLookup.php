<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\OAuth\Clients\Assertions;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\OAuth\Authorization\OAuthException;
use OCA\Mcp\OAuth\Storage\OAuthStore;
use OCA\Mcp\OAuth\Storage\TokenHasher;
use OCP\AppFramework\Utility\ITimeFactory;
use Throwable;

/** Checks grant ownership before remote authentication. Consumption still runs through the normal token service. */
final class AssertionGrantLookup {
	/**
	 * @param OAuthStore $store OAuth grant and spent refresh history.
	 * @param TokenHasher $hasher Hashes presented grants for lookup.
	 * @param ITimeFactory $time Server clock.
	 */
	public function __construct(private OAuthStore $store, private TokenHasher $hasher, private ITimeFactory $time) {}

	/**
	 * @param array<string,mixed> $params Token form containing a code or refresh token.
	 * @param string $clientId Client identity claimed by the assertion.
	 * @return void
	 * @throws OAuthException When the grant type is unsupported or the credential is missing, expired or belongs to another client.
	 * @throws PolicyUnavailable When the credential state cannot be read.
	 */
	public function requireMatch(array $params, string $clientId): void {
		$parameter = match ($params['grant_type'] ?? '') {
			'authorization_code' => 'code',
			'refresh_token' => 'refresh_token',
			default => throw new OAuthException('unsupported_grant_type', 'Unsupported grant_type'),
		};
		$value = $params[$parameter] ?? null;
		$row = is_string($value) && $value !== '' ? $this->find($parameter, $this->hasher->hash($value)) : null;
		if ($row === null || $row['client_id'] !== $clientId || (int)($row['refresh_expires'] ?? $row['expires_at']) < $this->time->getTime()) {
			throw new OAuthException('invalid_grant', 'Invalid OAuth grant');
		}
	}

	/**
	 * @param string $parameter Credential form parameter.
	 * @param string $hash Credential digest.
	 * @return array<string,mixed>|null Matching stored credential, including a spent refresh.
	 */
	private function find(string $parameter, string $hash): ?array {
		try {
			return $parameter === 'code'
				? $this->store->findCode($hash)
				: $this->store->findByRefresh($hash) ?? $this->store->findSpent($hash);
		} catch (Throwable $e) {
			throw new PolicyUnavailable('Cannot read the credential state', previous: $e);
		}
	}
}
