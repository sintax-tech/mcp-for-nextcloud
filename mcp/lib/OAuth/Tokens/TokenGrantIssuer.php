<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\OAuth\Tokens;

use OCA\Mcp\OAuth\Clients\ClientAdmission;
use OCA\Mcp\OAuth\Storage\OAuthStore;
use OCA\Mcp\OAuth\Storage\TokenHasher;
use OCP\AppFramework\Utility\ITimeFactory;

/** Issues the first token pair of a grant and formats token endpoint responses. */
final class TokenGrantIssuer {
	/**
	 * @param OAuthStore $store Token persistence.
	 * @param TokenHasher $hasher Credential hasher.
	 * @param ITimeFactory $time Clock.
	 */
	public function __construct(private OAuthStore $store, private TokenHasher $hasher, private ITimeFactory $time) {}

	/**
	 * Stores a new grant of the lineage's generation; runs under the mutex, in the transaction that consumed its code.
	 *
	 * @param string $uid Grant owner.
	 * @param string $clientId OAuth client ID.
	 * @param string $resource Protected resource URL.
	 * @param string $scope Granted scope.
	 * @param string $generation Credential generation.
	 * @param string $epoch Global credential epoch.
	 * @param string $clientGeneration Client admission generation.
	 * @param bool $signed Whether a client assertion authenticated the exchange.
	 * @return array<string,string|int> Token response.
	 */
	public function issue(string $uid, string $clientId, string $resource, string $scope, string $generation, string $epoch, string $clientGeneration, bool $signed): array {
		$access = $this->hasher->generate('at');
		$refresh = $this->hasher->generate('rt');
		$now = $this->time->getTime();
		$this->store->insertToken([
			'user_id' => $uid,
			'client_id' => $clientId,
			'resource' => $resource,
			'scope' => $scope,
			'access_hash' => $this->hasher->hash($access),
			'access_expires' => $now + TokenService::ACCESS_TTL,
			'refresh_hash' => $this->hasher->hash($refresh),
			'refresh_expires' => $now + TokenService::REFRESH_TTL,
			'created_at' => $now,
			'auth_global_epoch' => $epoch,
			'auth_gen' => $generation,
		] + ClientAdmission::stamp($clientId, $clientGeneration) + ($signed ? ['client_auth_method' => 'private_key_jwt'] : []), $now);
		return self::body($access, $refresh, $scope);
	}

	/**
	 * @param string $access Access token.
	 * @param string $refresh Refresh token.
	 * @param string $scope Granted scope.
	 * @return array<string,string|int> Token response.
	 */
	public static function body(string $access, string $refresh, string $scope): array {
		return [
			'access_token' => $access,
			'token_type' => 'Bearer',
			'expires_in' => TokenService::ACCESS_TTL,
			'refresh_token' => $refresh,
			'scope' => $scope,
		];
	}
}
