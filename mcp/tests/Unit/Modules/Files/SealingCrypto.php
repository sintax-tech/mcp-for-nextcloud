<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use Exception;
use OCP\Security\ICrypto;

/**
 * ICrypto computed the way OC\Security\Crypto of both pins computes it, so sizes and refusals are the native ones:
 * HKDF-SHA512 of the secret; AES-128-CBC with PKCS#7 padding under a 16-byte PBKDF2-SHA1 key (salt "phpseclib",
 * 1000 rounds and AES key length 16: phpseclib's defaults in 2.0.55 for NC34 and 3.0.55 for NC35); a random 16-byte
 * IV; HMAC-SHA512 over hex ciphertext and hex IV keyed with sha512(password . "a"); the form `hex|hex|hex|3`.
 * Decryption checks the HMAC before anything else.
 */
final class SealingCrypto implements ICrypto {
	/** @param string $secret the instance secret */
	public function __construct(private string $secret = 'unit-test-instance-secret') {
	}

	/** {@inheritDoc} */
	public function calculateHMAC(string $message, string $password = ''): string {
		return hash_hmac('sha512', $message, hash('sha512', ($password === '' ? $this->secret : $password) . 'a'), true);
	}

	/** {@inheritDoc} */
	public function encrypt(string $plaintext, string $password = ''): string {
		[$cipherKey, $macKey] = $this->keys($password);
		$iv = random_bytes(16);
		$encrypted = openssl_encrypt($plaintext, 'aes-128-cbc', $cipherKey, OPENSSL_RAW_DATA, $iv);
		if ($encrypted === false) {
			throw new Exception('Encrypting failed.');
		}
		[$ciphertext, $hexIv] = [bin2hex($encrypted), bin2hex($iv)];
		return $ciphertext . '|' . $hexIv . '|' . bin2hex($this->calculateHMAC($ciphertext . $hexIv, $macKey)) . '|3';
	}

	/** {@inheritDoc} */
	public function decrypt(string $authenticatedCiphertext, string $password = ''): string {
		[$cipherKey, $macKey] = $this->keys($password);
		$parts = explode('|', $authenticatedCiphertext);
		if (count($parts) !== 4 || $parts[3] !== '3' || !ctype_xdigit($parts[0] . $parts[1] . $parts[2])) {
			throw new Exception('Authenticated ciphertext could not be decoded.');
		}
		if (!hash_equals(bin2hex($this->calculateHMAC($parts[0] . $parts[1], $macKey)), $parts[2])) {
			throw new Exception('HMAC does not match.');
		}
		$plain = openssl_decrypt((string)hex2bin($parts[0]), 'aes-128-cbc', $cipherKey, OPENSSL_RAW_DATA, (string)hex2bin($parts[1]));
		if ($plain === false) {
			throw new Exception('Decryption failed');
		}
		return $plain;
	}

	/**
	 * @param string $password explicit password, '' for the instance secret
	 * @return array{string,string} the AES key and the HMAC password, derived as the pins derive them
	 */
	private function keys(string $password): array {
		$material = hash_hkdf('sha512', $password === '' ? $this->secret : $password);
		return [hash_pbkdf2('sha1', substr($material, 0, 32), 'phpseclib', 1000, 16, true), substr($material, 32)];
	}
}
