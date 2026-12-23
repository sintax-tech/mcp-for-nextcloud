<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: 2026 Damian Nowak <spam@nowaker.net>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\OAuth;

use OCA\Mcp\OAuth\Clients\RsaSignatureKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The JWK → OpenSSL key conversion is checked against OpenSSL's own encoding of the same generated key. */
final class RsaSignatureKeyTest extends TestCase {
	/** @return void */
	public function testTheRebuiltKeyIsExactlyTheKeyOpenSslExportsAndVerifiesItsSignature(): void {
		$private = ClientAssertionFixture::key();
		$key = RsaSignatureKey::fromJwk(ClientAssertionFixture::jwk($private, 'k1'));
		$this->assertNotNull($key);
		$this->assertSame(openssl_pkey_get_details($private)['key'], openssl_pkey_get_details($key)['key']);
		$this->assertTrue(openssl_sign('input', $signature, $private, OPENSSL_ALGO_SHA256));
		$this->assertSame(1, openssl_verify('input', $signature, $key, OPENSSL_ALGO_SHA256));
		$this->assertSame(0, openssl_verify('other input', $signature, $key, OPENSSL_ALGO_SHA256));
	}

	/** @return void */
	public function testAnRsaKeyShorterThan2048BitsIsNotUsable(): void {
		$this->assertNull(RsaSignatureKey::fromJwk(ClientAssertionFixture::jwk(ClientAssertionFixture::key('short'), 'k1')));
	}

	/**
	 * Keys that are not RSA signing keys for RS256, or whose members are not strict base64url.
	 *
	 * @return array<string, array{array<string,mixed>}>
	 */
	public static function unusable(): array {
		return [
			'elliptic curve' => [['kty' => 'EC']],
			'encryption key' => [['use' => 'enc']],
			'other algorithm' => [['alg' => 'PS256']],
			'no verify operation' => [['key_ops' => ['encrypt']]],
			'padded modulus' => [['n' => 'AQAB==']],
			'standard base64 exponent' => [['e' => 'AQ+B']],
			'missing modulus' => [['n' => null]],
			'zero exponent' => [['e' => 'AA']],
		];
	}

	/**
	 * @param array<string,mixed> $change members replacing those of a valid JWK (null removes one)
	 * @return void
	 */
	#[DataProvider('unusable')]
	public function testAKeyThatCannotVerifyRs256IsSkipped(array $change): void {
		$jwk = array_filter($change + ClientAssertionFixture::jwk(ClientAssertionFixture::key(), 'k1'), static fn ($value) => $value !== null);
		$this->assertNull(RsaSignatureKey::fromJwk($jwk));
	}

	/** @return void */
	public function testBase64UrlIsStrict(): void {
		$this->assertSame("\xfb\xff", RsaSignatureKey::base64Url('-_8'));
		$this->assertSame('', RsaSignatureKey::base64Url(''));
		foreach (['+_8', '-_8=', 'a b', 'A', "AQAB\n"] as $invalid) {
			$this->assertNull(RsaSignatureKey::base64Url($invalid), $invalid);
		}
	}
}
