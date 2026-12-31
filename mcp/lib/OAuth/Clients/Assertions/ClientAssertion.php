<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\OAuth\Clients\Assertions;

use OCA\Mcp\OAuth\Authorization\OAuthException;

/** An RS256 compact JWT with checked claims. The signature still needs to be verified against trusted keys. */
final readonly class ClientAssertion {
	public const TYPE = 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer';
	private const MAX_LIFETIME = 3600;
	private const CLOCK_SKEW = 60;

	/**
	 * @param string $clientId Asserted client.
	 * @param string $id Unique assertion ID.
	 * @param int $expires Expiry.
	 * @param string|null $keyId Optional key selector.
	 * @param string $input Signed bytes.
	 * @param string $signature Signature bytes.
	 */
	private function __construct(
		public string $clientId,
		public string $id,
		public int $expires,
		public ?string $keyId,
		public string $input,
		public string $signature,
	) {}

	/**
	 * @param mixed $jwt Compact assertion.
	 * @param list<string> $audiences Exact server audiences.
	 * @param int $now Current Unix time.
	 * @return self Parsed assertion.
	 * @throws OAuthException Invalid assertion.
	 */
	public static function parse(mixed $jwt, array $audiences, int $now): self {
		if (!is_string($jwt) || strlen($jwt) > 8192 || substr_count($jwt, '.') !== 2) {
			throw self::invalid();
		}
		[$header, $payload, $signature] = explode('.', $jwt);
		$headers = json_decode(self::decode($header) ?? '', false, 8);
		$claims = json_decode(self::decode($payload) ?? '', false, 8);
		$bytes = self::decode($signature);
		if (!$headers instanceof \stdClass || ($headers->alg ?? null) !== 'RS256' || $bytes === null
			|| property_exists($headers, 'crit') || property_exists($headers, 'b64')
			|| (property_exists($headers, 'kid') && (!is_string($headers->kid) || $headers->kid === ''))
			|| !$claims instanceof \stdClass) {
			throw self::invalid();
		}
		$client = $claims->iss ?? null;
		$id = $claims->jti ?? null;
		$exp = $claims->exp ?? null;
		$aud = $claims->aud ?? null;
		$aud = is_string($aud) ? [$aud] : $aud;
		if (!is_string($client) || $client === '' || ($claims->sub ?? null) !== $client
			|| !is_string($id) || $id === '' || strlen($id) > 255
			|| !is_int($exp) || $exp <= $now || $exp > $now + self::MAX_LIFETIME + self::CLOCK_SKEW
			|| !is_array($aud) || $aud !== array_filter($aud, 'is_string')
			|| !array_filter($aud, static fn (string $value): bool => in_array($value, $audiences, true))) {
			throw self::invalid();
		}
		foreach (['iat', 'nbf'] as $name) {
			if (property_exists($claims, $name) && (!is_int($claims->$name) || $claims->$name > $now + self::CLOCK_SKEW
				|| $claims->$name >= $exp || ($name === 'iat' && $claims->$name < $exp - self::MAX_LIFETIME))) {
				throw self::invalid();
			}
		}
		return new self($client, $id, $exp, $headers->kid ?? null, $header . '.' . $payload, $bytes);
	}

	/**
	 * @param string $value Base64url value.
	 * @return string|null Canonically decoded bytes.
	 */
	public static function decode(string $value): ?string {
		if (preg_match('/\\A[A-Za-z0-9_-]+\\z/', $value) !== 1) {
			return null;
		}
		$bytes = base64_decode(strtr($value, '-_', '+/'), true);
		return is_string($bytes) && rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=') === $value ? $bytes : null;
	}

	/** @return OAuthException Uniform endpoint error for unsuccessful client authentication. */
	public static function invalid(): OAuthException {
		return new OAuthException('invalid_client', 'Client authentication failed');
	}
}
