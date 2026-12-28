<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\OAuth\Clients\Assertions;

/** Adapts public RSA JWKs to OpenSSL SubjectPublicKeyInfo for RS256 verification. */
final class RsaAssertionSignature {
	/**
	 * @param ClientAssertion $assertion JWT to verify.
	 * @param list<mixed> $keys Candidate JWKs.
	 * @return bool Whether a matching signing key verifies the assertion.
	 */
	public function verifies(ClientAssertion $assertion, array $keys): bool {
		foreach (array_slice($keys, 0, 32) as $key) {
			if (!is_array($key) || ($key['kty'] ?? null) !== 'RSA'
				|| ($key['use'] ?? 'sig') !== 'sig' || ($key['alg'] ?? 'RS256') !== 'RS256'
				|| (isset($key['key_ops']) && (!is_array($key['key_ops']) || !in_array('verify', $key['key_ops'], true)))
				|| ($assertion->keyId !== null && $assertion->keyId !== ($key['kid'] ?? null))) {
				continue;
			}
			$pem = $this->publicKey($key);
			if ($pem !== null && openssl_verify($assertion->input, $assertion->signature, $pem, OPENSSL_ALGO_SHA256) === 1) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array<string,mixed> $key RSA JWK.
	 * @return string|null PEM public key.
	 */
	private function publicKey(array $key): ?string {
		$n = is_string($key['n'] ?? null) ? ClientAssertion::decode($key['n']) : null;
		$e = is_string($key['e'] ?? null) ? ClientAssertion::decode($key['e']) : null;
		if ($n === null || strlen($n) < 256 || strlen($n) > 1024 || $n[0] === "\0"
			|| (strlen($n) === 256 && ord($n[0]) < 128)
			|| $e === null || strlen($e) > 4 || $e[0] === "\0" || $e === "\1"
			|| (ord($e[strlen($e) - 1]) & 1) === 0) {
			return null;
		}
		$rsa = self::der(0x30, self::integer($n) . self::integer($e));
		$algorithm = hex2bin('300d06092a864886f70d0101010500'); // rsaEncryption with NULL parameters
		$spki = self::der(0x30, $algorithm . self::der(0x03, "\0" . $rsa));
		return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
	}

	/**
	 * @param string $value Unsigned nonzero big-endian integer.
	 * @return string DER integer.
	 */
	private static function integer(string $value): string {
		return self::der(0x02, ord($value[0]) >= 128 ? "\0" . $value : $value);
	}

	/**
	 * @param int $tag DER tag.
	 * @param string $value DER content up to 65535 bytes.
	 * @return string Encoded value.
	 */
	private static function der(int $tag, string $value): string {
		$size = strlen($value);
		if ($size < 128) {
			return chr($tag) . chr($size) . $value;
		}
		return chr($tag) . ($size < 256 ? "\x81" . chr($size) : "\x82" . pack('n', $size)) . $value;
	}
}
