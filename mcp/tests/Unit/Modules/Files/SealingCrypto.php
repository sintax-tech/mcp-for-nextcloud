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
 * ICrypto with the shape and guarantees of OC\Security\Crypto of both pins: AES-256-CTR under a key derived from a
 * secret, encrypt-then-MAC with HMAC-SHA512 over ciphertext and IV, `hex|hex|hex|3`, and decrypt refusing any change.
 */
final class SealingCrypto implements ICrypto {
	/** @param string $secret the instance secret */
	public function __construct(private string $secret = 'unit-test-instance-secret') {
	}

	/** {@inheritDoc} */
	public function calculateHMAC(string $message, string $password = ''): string {
		return hash_hmac('sha512', $message, $password === '' ? $this->secret : $password, true);
	}

	/** {@inheritDoc} */
	public function encrypt(string $plaintext, string $password = ''): string {
		$key = hash_hkdf('sha512', $password === '' ? $this->secret : $password);
		$iv = random_bytes(16);
		$ciphertext = bin2hex((string)openssl_encrypt($plaintext, 'aes-256-ctr', substr($key, 0, 32), OPENSSL_RAW_DATA, $iv));
		$hexIv = bin2hex($iv);
		return $ciphertext . '|' . $hexIv . '|' . bin2hex($this->calculateHMAC($ciphertext . $hexIv, substr($key, 32))) . '|3';
	}

	/** {@inheritDoc} */
	public function decrypt(string $authenticatedCiphertext, string $password = ''): string {
		$key = hash_hkdf('sha512', $password === '' ? $this->secret : $password);
		$parts = explode('|', $authenticatedCiphertext);
		if (count($parts) !== 4 || $parts[3] !== '3' || !ctype_xdigit($parts[0] . $parts[1] . $parts[2])) {
			throw new Exception('Authenticated ciphertext could not be decoded.');
		}
		if (!hash_equals(bin2hex($this->calculateHMAC($parts[0] . $parts[1], substr($key, 32))), $parts[2])) {
			throw new Exception('HMAC does not match.');
		}
		$plain = openssl_decrypt((string)hex2bin($parts[0]), 'aes-256-ctr', substr($key, 0, 32), OPENSSL_RAW_DATA, (string)hex2bin($parts[1]));
		if ($plain === false) {
			throw new Exception('Decryption failed');
		}
		return $plain;
	}
}
