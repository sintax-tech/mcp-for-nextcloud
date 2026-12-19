<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: 2026 Damian Nowak <spam@nowaker.net>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\OAuth\Tokens;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\OAuth\Authorization\OAuthException;
use OCA\Mcp\OAuth\Clients\ClientKeys;
use OCA\Mcp\OAuth\Clients\ClientMetadataFetcher;
use OCA\Mcp\OAuth\Clients\RsaSignatureKey;
use OCA\Mcp\OAuth\Storage\AssertionReplay;
use OCP\AppFramework\Utility\ITimeFactory;
use Throwable;

/**
 * private_key_jwt client authentication at the token endpoint (OpenID Connect Core §9, RFC 7521 §4.2, RFC 7523 §2.2
 * and §3) for Client ID Metadata Document clients that publish signing keys.
 *
 * The assertion is an RS256 JWS whose `iss` and `sub` are the client_id, whose `aud` names this authorization server
 * (its issuer identifier or token endpoint), with an `exp` at most MAX_LIFETIME ahead and a `jti` used once. Its
 * signature must verify with a key of the client's own metadata document, fetched under the same allowlist as at the
 * authorization endpoint. Native and self-hosted clients publish no document and cannot use this method.
 *
 * A request without `client_assertion` is a public client request, unchanged. Every failure happens before any code or
 * refresh token is looked at, so a refused assertion consumes nothing.
 */
class ClientAssertionVerifier {
	public const METHOD = 'private_key_jwt';
	public const TYPE = 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer';

	/** Longest accepted assertion, in bytes. */
	private const MAX_LENGTH = 8192;
	/** Clock skew tolerated on `exp`, `nbf` and `iat`, in seconds. */
	public const LEEWAY = 60;
	/** Latest accepted `exp`, in seconds from now; with LEEWAY it bounds how long a `jti` is remembered. */
	private const MAX_LIFETIME = 3600;

	/**
	 * @param ClientMetadataFetcher $documents allowlisted client metadata documents
	 * @param ClientKeys $keys the keys a document publishes
	 * @param AssertionReplay $replay single use of `jti`
	 * @param ITimeFactory $time clock
	 * @param ResourceUrl $urls issuer and token endpoint of this installation
	 */
	public function __construct(
		private ClientMetadataFetcher $documents,
		private ClientKeys $keys,
		private AssertionReplay $replay,
		private ITimeFactory $time,
		private ResourceUrl $urls,
	) {}

	/**
	 * @param array<string,mixed> $params token request parameters
	 * @param string $authorization raw Authorization header of the request ('' when absent)
	 * @return string|null the authenticated client_id, or null when the request carries no client assertion
	 * @throws OAuthException invalid_request when the assertion type is wrong or a second authentication method is
	 *     used; invalid_client when the assertion does not authenticate the client
	 * @throws PolicyUnavailable when the replay storage fails; the client is not authenticated then
	 */
	public function authenticate(array $params, string $authorization): ?string {
		if (!array_key_exists('client_assertion', $params) && !array_key_exists('client_assertion_type', $params)) {
			return null;
		}
		if (($params['client_assertion_type'] ?? null) !== self::TYPE) {
			throw new OAuthException('invalid_request', 'Unsupported client_assertion_type');
		}
		if ($authorization !== '') {
			// RFC 6749 §2.3: a client uses one authentication method per request.
			throw new OAuthException('invalid_request', 'Use only one client authentication method');
		}
		$assertion = $params['client_assertion'] ?? null;
		$parts = is_string($assertion) && strlen($assertion) <= self::MAX_LENGTH ? explode('.', $assertion) : [];
		$header = count($parts) === 3 ? self::json($parts[0]) : null;
		$claims = count($parts) === 3 ? self::json($parts[1]) : null;
		$signature = count($parts) === 3 ? RsaSignatureKey::base64Url($parts[2]) : null;
		if ($header === null || $claims === null || $signature === null) {
			throw self::refused();
		}
		$clientId = $claims['iss'] ?? null;
		if (($header['alg'] ?? null) !== 'RS256' || array_key_exists('crit', $header) || !is_string($clientId)
			|| ($claims['sub'] ?? null) !== $clientId
			|| (array_key_exists('client_id', $params) && $params['client_id'] !== $clientId)) {
			throw self::refused();
		}
		$acceptedUntil = $this->checkClaims($claims, $this->time->getTime());
		$kid = is_string($header['kid'] ?? null) ? $header['kid'] : null;
		if (!$this->signed($parts[0] . '.' . $parts[1], $signature, $kid, $this->keys->keys($this->documents->fetch($clientId)))) {
			throw self::refused();
		}
		// The downloads above may take seconds: the deadline is checked again, and the replay record uses, the time
		// the assertion is actually relied on.
		$now = $this->time->getTime();
		if ($acceptedUntil <= $now) {
			throw self::refused();
		}
		try {
			$first = $this->replay->spend($clientId, (string)$claims['jti'], $acceptedUntil, $now);
		} catch (Throwable $e) {
			throw new PolicyUnavailable('Cannot record the client assertion', previous: $e);
		}
		if (!$first) {
			throw new OAuthException('invalid_client', 'Client assertion already used');
		}
		return $clientId;
	}

	/**
	 * @param array<string,mixed> $claims assertion claims
	 * @param int $now current time
	 * @return int acceptedUntil() of the assertion, which is how long its `jti` must be remembered
	 * @throws OAuthException invalid_client when the audience, the validity window or the identifier is unacceptable
	 */
	private function checkClaims(array $claims, int $now): int {
		$audiences = is_string($claims['aud'] ?? null) ? [$claims['aud']] : ($claims['aud'] ?? null);
		$ours = is_array($audiences) && array_filter($audiences, fn ($aud): bool => is_string($aud)
			&& (ResourceUrl::sameResource($aud, $this->urls->issuer()) || ResourceUrl::sameResource($aud, $this->urls->endpoint('oauth/token')))) !== [];
		$exp = $claims['exp'] ?? null;
		$jti = $claims['jti'] ?? null;
		if (!$ours || !is_int($exp) && !is_float($exp) || self::acceptedUntil($exp) <= $now || $exp > $now + self::MAX_LIFETIME + self::LEEWAY
			|| !is_string($jti) || $jti === '' || strlen($jti) > 255
			|| self::future($claims, 'nbf', $now) || self::future($claims, 'iat', $now)) {
			throw self::refused();
		}
		return self::acceptedUntil($exp);
	}

	/**
	 * The one definition of how long an assertion stays acceptable: the expiry check refuses it from this second on, and
	 * AssertionReplay keeps its `jti` until this second, so a replay is refused for as long as the clock skew would
	 * still accept the assertion.
	 *
	 * @param int|float $exp the assertion's `exp`
	 * @return int the first second at which the assertion is refused as expired
	 */
	public static function acceptedUntil(int|float $exp): int {
		return (int)ceil($exp) + self::LEEWAY;
	}

	/**
	 * @param string $input the signing input (`header.payload`)
	 * @param string $signature the decoded signature
	 * @param string|null $kid the header's key id; null tries every key of the set
	 * @param list<array<string,mixed>> $keys the client's JWKs
	 * @return bool true when one RS256 key of the client verifies the signature
	 */
	private function signed(string $input, string $signature, ?string $kid, array $keys): bool {
		foreach ($keys as $jwk) {
			if ($kid !== null && ($jwk['kid'] ?? null) !== $kid) {
				continue;
			}
			$key = RsaSignatureKey::fromJwk($jwk);
			if ($key !== null && openssl_verify($input, $signature, $key, OPENSSL_ALGO_SHA256) === 1) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array<string,mixed> $claims assertion claims
	 * @param string $name `nbf` or `iat`
	 * @param int $now current time
	 * @return bool true when the claim is present and not a NumericDate at most LEEWAY seconds ahead
	 */
	private static function future(array $claims, string $name, int $now): bool {
		if (!array_key_exists($name, $claims)) {
			return false;
		}
		$value = $claims[$name];
		return !is_int($value) && !is_float($value) || $value > $now + self::LEEWAY;
	}

	/**
	 * @param string $segment base64url JSON segment of the compact JWS
	 * @return array<string,mixed>|null the decoded object, or null when it is not a JSON object
	 */
	private static function json(string $segment): ?array {
		$decoded = RsaSignatureKey::base64Url($segment);
		$data = $decoded === null ? null : json_decode($decoded, true);
		return is_array($data) && !array_is_list($data) ? $data : null;
	}

	/** @return OAuthException the fixed answer to an assertion that does not authenticate the client */
	private static function refused(): OAuthException {
		return new OAuthException('invalid_client', 'Invalid client assertion');
	}
}
