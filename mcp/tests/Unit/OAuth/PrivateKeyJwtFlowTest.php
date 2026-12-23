<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-FileCopyrightText: 2026 Damian Nowak <spam@nowaker.net>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\OAuth;

use OCA\Mcp\Migration\Version001800Date20261219000000;
use OCA\Mcp\OAuth\Clients\ClientKeys;
use OCA\Mcp\OAuth\Clients\ClientMetadataFetcher;
use OCA\Mcp\OAuth\Storage\AssertionReplay;
use OCA\Mcp\OAuth\Tokens\ClientAssertionVerifier;
use OCA\Mcp\OAuth\Tokens\ResourceUrl;
use OCA\Mcp\Tests\Unit\SqliteDatabase;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * private_key_jwt through the real token endpoint: OAuthController::token() with the real verifier, client metadata
 * fetcher, key set download and replay table (SQLite, created by its migration). Only HTTP is a double, serving a
 * synthetic CIMD client whose keys the test generates.
 */
final class PrivateKeyJwtFlowTest extends TestCase {
	private const CLIENT = 'https://chatgpt.com/oauth/synthetic/client.json';
	private const JWKS = 'https://chatgpt.com/oauth/synthetic/jwks.json';
	private const ISSUER = 'https://cloud.example.org/apps/mcp';
	private const NOW = 1_000_000;

	/** @var array<string,string> served documents by URL */
	private array $served = [];
	/** @var list<string> URLs requested, in order */
	private array $fetched = [];
	private int $jti = 0;
	/** Clock of the verifier and of its replay records; the token service keeps the rig's fixed time. */
	private int $clock = self::NOW;
	/** The replay table, built by the migration. */
	private SqliteDatabase $replayTable;
	/** @var (\Closure(string): void)|null called with each URL as its download starts, to move the clock meanwhile */
	private ?\Closure $duringFetch = null;

	/**
	 * A rig whose token endpoint authenticates assertions, serving a document that publishes $keys at its jwks_uri.
	 *
	 * @param list<array<string,mixed>>|null $keys the published JWKs; null publishes the 'client' fixture key as k1
	 * @param array<string,mixed> $document members replacing those of the served metadata document (null removes one)
	 * @return TokenEndpointRig the rig
	 */
	private function rig(?array $keys = null, array $document = []): TokenEndpointRig {
		$this->served = [
			self::CLIENT => json_encode(array_filter($document + ['client_id' => self::CLIENT, 'client_name' => 'Synthetic',
				'redirect_uris' => [TokenEndpointRig::REDIRECT], 'token_endpoint_auth_method' => 'private_key_jwt',
				'token_endpoint_auth_methods_supported' => ['none', 'private_key_jwt'], 'jwks_uri' => self::JWKS],
				static fn ($value) => $value !== null)),
			self::JWKS => json_encode(['keys' => $keys ?? [ClientAssertionFixture::jwk(ClientAssertionFixture::key(), 'k1')]]),
		];
		$http = $this->createMock(IClient::class);
		$http->method('get')->willReturnCallback(function (string $url): IResponse {
			$this->fetched[] = $url;
			if ($this->duringFetch !== null) {
				($this->duringFetch)($url);
			}
			$stream = fopen('php://memory', 'w+');
			fwrite($stream, $this->served[$url] ?? '');
			rewind($stream);
			$response = $this->createMock(IResponse::class);
			$response->method('getStatusCode')->willReturn(isset($this->served[$url]) ? 200 : 404);
			$response->method('getHeader')->willReturn('');
			$response->method('getBody')->willReturn($stream);
			return $response;
		});
		$clients = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($http);
		$caches = $this->createMock(ICacheFactory::class);
		$caches->method('createDistributed')->willReturnCallback(fn () => $this->createMock(ICache::class));
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturn('chatgpt.com');
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->clock);
		$urls = $this->createMock(ResourceUrl::class);
		$urls->method('issuer')->willReturn(self::ISSUER);
		$urls->method('endpoint')->willReturnCallback(fn (string $path): string => self::ISSUER . '/' . $path);
		$this->replayTable = new SqliteDatabase($this, [new Version001800Date20261219000000()]);
		$replay = new AssertionReplay($this->replayTable->connection());
		$rig = new TokenEndpointRig($this);
		$rig->assertions = new ClientAssertionVerifier(new ClientMetadataFetcher($clients, $config, $caches),
			new ClientKeys($clients, $caches), $replay, $time, $urls);
		return $rig;
	}

	/**
	 * A fresh assertion of the synthetic client.
	 *
	 * @param array<string,mixed> $claims claims replacing the valid ones (null removes one)
	 * @param array<string,mixed> $header header members replacing the valid ones
	 * @param string $key fixture key that signs, or '' for no signature
	 * @return string the compact JWS
	 */
	private function assertion(array $claims = [], array $header = [], string $key = 'client'): string {
		$claims = array_filter($claims + ['iss' => self::CLIENT, 'sub' => self::CLIENT, 'aud' => self::ISSUER,
			'exp' => self::NOW + 300, 'iat' => self::NOW, 'jti' => 'jti-' . ++$this->jti], static fn ($value) => $value !== null);
		return ClientAssertionFixture::sign($header + ['alg' => 'RS256', 'kid' => 'k1', 'typ' => 'JWT'], $claims,
			$key === '' ? null : ClientAssertionFixture::key($key));
	}

	/**
	 * @param string $assertion the client assertion
	 * @return array<string,string> its token request parameters
	 */
	private static function signed(string $assertion): array {
		return ['client_assertion_type' => ClientAssertionVerifier::TYPE, 'client_assertion' => $assertion];
	}

	/**
	 * @param TokenEndpointRig $rig the rig
	 * @param array<string,mixed> $extra parameters added to the code exchange
	 * @param string|null $code the code to exchange; null issues a fresh one
	 * @return array{status:int, body:array<string,mixed>} the answer
	 */
	private function exchange(TokenEndpointRig $rig, array $extra, ?string $code = null): array {
		return $rig->token($extra + TokenEndpointRig::exchange($code ?? $rig->code(self::CLIENT)));
	}

	/**
	 * @param array{status:int, body:array<string,mixed>} $answer the answer
	 * @param int $status expected HTTP status
	 * @param string $error expected OAuth error
	 * @return void
	 */
	private function assertRefused(array $answer, int $status, string $error): void {
		$this->assertSame([$status, $error], [$answer['status'], $answer['body']['error'] ?? null], json_encode($answer['body']) ?: '');
		$this->assertArrayNotHasKey('access_token', $answer['body']);
	}

	/** @return void */
	public function testASignedExchangeIssuesAGrantBoundToTheMethodAndASignedRefreshRotatesIt(): void {
		$rig = $this->rig();
		$first = $this->exchange($rig, ['client_id' => self::CLIENT] + self::signed($this->assertion()));
		$this->assertSame(200, $first['status'], json_encode($first['body']) ?: '');
		$this->assertNotNull($rig->authenticator->authenticate('Bearer ' . $first['body']['access_token'], TokenEndpointRig::RESOURCE));
		$this->assertSame([ClientAssertionVerifier::METHOD], array_column($rig->store->tokens, 'client_auth'));
		$next = $rig->token(['grant_type' => 'refresh_token', 'refresh_token' => $first['body']['refresh_token']] + self::signed($this->assertion()));
		$this->assertSame(200, $next['status'], json_encode($next['body']) ?: '');
		$this->assertSame([self::CLIENT, self::JWKS, self::CLIENT, self::JWKS], $this->fetched, 'without a cache, each request downloads both');
	}

	/** @return void */
	public function testTheAssertionAloneIdentifiesTheClientAndItsTokenEndpointAudienceIsAccepted(): void {
		$rig = $this->rig();
		$answer = $this->exchange($rig, self::signed($this->assertion(['aud' => [self::ISSUER . '/oauth/token', 'https://elsewhere.example']])));
		$this->assertSame(200, $answer['status'], json_encode($answer['body']) ?: '');
	}

	/** @return void */
	public function testAGrantObtainedWithAnAssertionIsNotRefreshedWithoutOneAndKeepsItsRefreshToken(): void {
		$rig = $this->rig();
		$refresh = $this->exchange($rig, self::signed($this->assertion()))['body']['refresh_token'];
		$this->assertRefused($rig->token(['grant_type' => 'refresh_token', 'refresh_token' => $refresh, 'client_id' => self::CLIENT]), 401, 'invalid_client');
		$this->assertSame(200, $rig->token(['grant_type' => 'refresh_token', 'refresh_token' => $refresh] + self::signed($this->assertion()))['status']);
	}

	/** @return void */
	public function testThePublicFlowOfAClientThatPublishesKeysIsUnchanged(): void {
		$rig = $this->rig();
		$first = $this->exchange($rig, ['client_id' => self::CLIENT]);
		$this->assertSame(200, $first['status'], json_encode($first['body']) ?: '');
		$next = $rig->token(['grant_type' => 'refresh_token', 'refresh_token' => $first['body']['refresh_token'], 'client_id' => self::CLIENT]);
		$this->assertSame(200, $next['status'], json_encode($next['body']) ?: '');
		$this->assertSame([], array_column($rig->store->tokens, 'client_auth'), 'a public grant records no client authentication');
		$this->assertSame([], $this->fetched, 'a public request never downloads the document at the token endpoint');
	}

	/** @return void */
	public function testAnAssertionIsUsedOnce(): void {
		$rig = $this->rig();
		$assertion = $this->assertion();
		$this->assertSame(200, $this->exchange($rig, self::signed($assertion))['status']);
		$answer = $this->exchange($rig, self::signed($assertion));
		$this->assertRefused($answer, 401, 'invalid_client');
		$this->assertSame('Client assertion already used', $answer['body']['error_description']);
	}

	/**
	 * The replay record lives exactly as long as the assertion is accepted: through the clock skew after `exp`, so a
	 * replay at the last accepted second is still recognized, and no longer.
	 *
	 * @return void
	 */
	public function testTheReplayRecordCoversTheWholeAcceptanceWindowIncludingClockSkew(): void {
		$rig = $this->rig();
		$exp = self::NOW + 300;
		$acceptedUntil = $exp + ClientAssertionVerifier::LEEWAY;
		$this->assertSame($acceptedUntil, ClientAssertionVerifier::acceptedUntil($exp));
		$assertion = $this->assertion(['exp' => $exp]);
		$this->assertSame(self::CLIENT, $rig->assertions->authenticate(self::signed($assertion), ''));
		$this->assertSame([$acceptedUntil], array_map('intval', $this->replayTable->dbal->fetchFirstColumn(
			'SELECT expires_at FROM ' . AssertionReplay::TABLE)), 'the record ends where acceptance ends');
		$this->clock = $acceptedUntil - 1;
		$this->assertAuthenticationRefused($rig, $assertion, 'Client assertion already used');
		$this->assertSame(self::CLIENT, $rig->assertions->authenticate(self::signed($this->assertion(['exp' => $exp])), ''),
			'a fresh assertion with the same exp is still accepted at that second');
		$this->clock = $acceptedUntil;
		$this->assertAuthenticationRefused($rig, $assertion, 'Invalid client assertion');
	}

	/**
	 * The acceptance deadline is checked again after the document and key set are downloaded and the signature verified:
	 * an assertion valid when the request arrived but past acceptedUntil() once validation ends issues nothing and leaves
	 * no replay record.
	 *
	 * @return void
	 */
	public function testAnAssertionWhoseValidationCrossesTheDeadlineIsRefused(): void {
		$rig = $this->rig();
		$exp = self::NOW + 300;
		$this->clock = ClientAssertionVerifier::acceptedUntil($exp) - 1;
		$this->duringFetch = function (string $url) use ($exp): void {
			if ($url === self::JWKS) {
				$this->clock = ClientAssertionVerifier::acceptedUntil($exp);
			}
		};
		$answer = $this->exchange($rig, self::signed($this->assertion(['exp' => $exp])));
		$this->assertRefused($answer, 401, 'invalid_client');
		$this->assertSame([self::CLIENT, self::JWKS], $this->fetched, 'the deadline passed during validation, not before it');
		$this->assertSame([], $rig->store->tokens, 'no grant was issued');
		$this->assertSame([], $this->replayTable->dbal->fetchFirstColumn('SELECT jti_hash FROM ' . AssertionReplay::TABLE), 'nothing was recorded');
	}

	/**
	 * @param TokenEndpointRig $rig the rig
	 * @param string $assertion the client assertion
	 * @param string $description the expected invalid_client description
	 * @return void
	 */
	private function assertAuthenticationRefused(TokenEndpointRig $rig, string $assertion, string $description): void {
		try {
			$rig->assertions->authenticate(self::signed($assertion), '');
			$this->fail('the assertion must be refused');
		} catch (\OCA\Mcp\OAuth\Authorization\OAuthException $e) {
			$this->assertSame(['invalid_client', $description], [$e->error, $e->getMessage()]);
		}
	}

	/**
	 * Assertions and requests that must not authenticate the client.
	 *
	 * @return array<string, array{array<string,mixed>, array<string,mixed>, string, array<string,mixed>}>
	 */
	public static function refused(): array {
		$now = self::NOW;
		return [
			'signed by a key the client does not publish' => [[], [], 'other', []],
			'unsigned (alg none)' => [[], ['alg' => 'none'], '', []],
			'HMAC algorithm' => [[], ['alg' => 'HS256'], 'client', []],
			'critical header' => [[], ['crit' => ['exp']], 'client', []],
			'unknown key id' => [[], ['kid' => 'k2'], 'client', []],
			'expired' => [['exp' => $now - 61], [], 'client', []],
			'expiry too far ahead' => [['exp' => $now + 3661 + 1], [], 'client', []],
			'no expiry' => [['exp' => null], [], 'client', []],
			'not valid yet' => [['nbf' => $now + 120], [], 'client', []],
			'issued in the future' => [['iat' => $now + 120], [], 'client', []],
			'no jti' => [['jti' => null], [], 'client', []],
			'another audience' => [['aud' => 'https://other.example.org/apps/mcp'], [], 'client', []],
			'subject differs from issuer' => [['sub' => 'https://chatgpt.com/oauth/other/client.json'], [], 'client', []],
			'another client_id parameter' => [[], [], 'client', ['client_id' => 'https://chatgpt.com/oauth/other/client.json']],
			'self-hosted client' => [['iss' => TokenEndpointRig::CLIENT, 'sub' => TokenEndpointRig::CLIENT], [], 'client', []],
			'host outside the allowlist' => [['iss' => 'https://example.com/client.json', 'sub' => 'https://example.com/client.json'], [], 'client', []],
			'not a JWS' => [[], [], 'client', ['client_assertion' => 'a.b']],
		];
	}

	/**
	 * @param array<string,mixed> $claims claim changes
	 * @param array<string,mixed> $header header changes
	 * @param string $key signing key
	 * @param array<string,mixed> $params request parameter changes
	 * @return void
	 */
	#[DataProvider('refused')]
	public function testARefusedAssertionIsAnInvalidClientAndConsumesNothing(array $claims, array $header, string $key, array $params): void {
		$rig = $this->rig();
		$code = $rig->code(self::CLIENT);
		$this->assertRefused($this->exchange($rig, $params + self::signed($this->assertion($claims, $header, $key)), $code), 401, 'invalid_client');
		$retry = $this->exchange($rig, self::signed($this->assertion()), $code);
		$this->assertSame(200, $retry['status'], 'the code survives a refused client authentication');
	}

	/** @return void */
	public function testAFailingReplayStorageIsTemporarilyUnavailableAndConsumesNothing(): void {
		$rig = $this->rig();
		$code = $rig->code(self::CLIENT);
		$this->replayTable->dbal->executeStatement('ALTER TABLE ' . AssertionReplay::TABLE . ' RENAME TO unavailable');
		$this->assertRefused($this->exchange($rig, self::signed($this->assertion()), $code), 503, 'temporarily_unavailable');
		$this->replayTable->dbal->executeStatement('ALTER TABLE unavailable RENAME TO ' . AssertionReplay::TABLE);
		$this->assertSame(200, $this->exchange($rig, self::signed($this->assertion()), $code)['status'], 'the code survives');
	}

	/** @return void */
	public function testASecondAuthenticationMethodOrAnotherAssertionTypeIsAnInvalidRequest(): void {
		$rig = $this->rig();
		$both = $rig->token(self::signed($this->assertion()) + TokenEndpointRig::exchange($rig->code(self::CLIENT)), TokenEndpointRig::basic(self::CLIENT));
		$this->assertRefused($both, 400, 'invalid_request');
		$this->assertRefused($this->exchange($rig, ['client_assertion_type' => 'urn:example:other'] + self::signed($this->assertion())), 400, 'invalid_request');
	}

	/** @return void */
	public function testKeysAreOnlyUsedFromTheClientHostAndInlineKeysVerify(): void {
		$rig = $this->rig(null, ['jwks_uri' => 'https://keys.example.net/jwks.json']);
		$this->assertRefused($this->exchange($rig, self::signed($this->assertion())), 401, 'invalid_client');
		$this->assertNotContains('https://keys.example.net/jwks.json', $this->fetched);
		$inline = $this->rig(null, ['jwks' => ['keys' => [ClientAssertionFixture::jwk(ClientAssertionFixture::key(), 'k1')]], 'jwks_uri' => null]);
		$this->assertSame(200, $this->exchange($inline, self::signed($this->assertion()))['status']);
	}

	/** @return void */
	public function testAShortRsaKeyNeverAuthenticates(): void {
		$rig = $this->rig([ClientAssertionFixture::jwk(ClientAssertionFixture::key('short'), 'k1')]);
		$this->assertRefused($this->exchange($rig, self::signed($this->assertion([], [], 'short'))), 401, 'invalid_client');
	}
}
