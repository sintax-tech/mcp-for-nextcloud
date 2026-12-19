<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: 2026 Damian Nowak <spam@nowaker.net>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\OAuth\Clients;

use OpenSSLAsymmetricKey;

/**
 * An RSA public JSON Web Key (RFC 7517 §4, RFC 7518 §6.3.1) as an OpenSSL key that verifies RS256 signatures.
 *
 * OpenSSL performs the verification. This class only re-encodes the key's modulus and exponent as the DER
 * SubjectPublicKeyInfo OpenSSL reads. Nextcloud 35 ships a JWT library in its own 3rdparty directory and Nextcloud 34
 * does not, so a copy bundled with the app could conflict with the server's.
 */
final class RsaSignatureKey {
	/** NIST SP 800-131A and RFC 7518 §3.3: shorter RSA keys are refused. */
	public const MIN_BITS = 2048;

	/** DER AlgorithmIdentifier of rsaEncryption (OID 1.2.840.113549.1.1.1) with NULL parameters. */
	private const RSA_ALGORITHM = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";

	/** Static helpers only. */
	private function __construct() {
	}

	/**
	 * @param array<string,mixed> $jwk one entry of a JWK Set
	 * @return OpenSSLAsymmetricKey|null the public key, or null when the entry is not an RSA signing key for RS256 of at
	 *     least MIN_BITS (other key types and uses are skipped, never an error)
	 */
	public static function fromJwk(array $jwk): ?OpenSSLAsymmetricKey {
		if (($jwk['kty'] ?? null) !== 'RSA' || !in_array($jwk['use'] ?? 'sig', ['sig'], true)
			|| !in_array($jwk['alg'] ?? 'RS256', ['RS256'], true)
			|| (isset($jwk['key_ops']) && (!is_array($jwk['key_ops']) || !in_array('verify', $jwk['key_ops'], true)))) {
			return null;
		}
		$modulus = is_string($jwk['n'] ?? null) ? self::base64Url($jwk['n']) : null;
		$exponent = is_string($jwk['e'] ?? null) ? self::base64Url($jwk['e']) : null;
		if ($modulus === null || $exponent === null || ltrim($modulus, "\0") === '' || ltrim($exponent, "\0") === '') {
			return null;
		}
		$rsaKey = self::der(0x30, self::integer($modulus) . self::integer($exponent));
		$spki = self::der(0x30, self::RSA_ALGORITHM . self::der(0x03, "\0" . $rsaKey));
		$pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
		$key = openssl_pkey_get_public($pem);
		if ($key === false) {
			return null;
		}
		$details = openssl_pkey_get_details($key);
		return is_array($details) && ($details['type'] ?? null) === OPENSSL_KEYTYPE_RSA && ($details['bits'] ?? 0) >= self::MIN_BITS
			? $key : null;
	}

	/**
	 * Strict base64url without padding (RFC 7515 §2): any other character, padding or impossible length refuses.
	 *
	 * @param string $value encoded value
	 * @return string|null the decoded bytes, or null when the value is not strict base64url
	 */
	public static function base64Url(string $value): ?string {
		if (preg_match('/\A[A-Za-z0-9_-]*\z/', $value) !== 1 || strlen($value) % 4 === 1) {
			return null;
		}
		$decoded = base64_decode(strtr($value, '-_', '+/'), true);
		return is_string($decoded) ? $decoded : null;
	}

	/**
	 * @param string $magnitude big-endian unsigned integer
	 * @return string its DER INTEGER, minimal and positive
	 */
	private static function integer(string $magnitude): string {
		$magnitude = ltrim($magnitude, "\0");
		return self::der(0x02, (ord($magnitude[0]) & 0x80) !== 0 ? "\0" . $magnitude : $magnitude);
	}

	/**
	 * @param int $tag DER tag
	 * @param string $content encoded content
	 * @return string the tag, its definite length and the content
	 */
	private static function der(int $tag, string $content): string {
		$length = strlen($content);
		if ($length < 0x80) {
			return chr($tag) . chr($length) . $content;
		}
		$bytes = ltrim(pack('N', $length), "\0");
		return chr($tag) . chr(0x80 | strlen($bytes)) . $bytes . $content;
	}
}
