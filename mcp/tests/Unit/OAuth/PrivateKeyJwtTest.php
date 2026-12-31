<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\OAuth;

use Closure;
use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\Db\ClientAssertionMapper;
use OCA\Mcp\Migration\Version000500Date20260930000000;
use OCA\Mcp\Migration\Version000700Date20261001000000;
use OCA\Mcp\Migration\Version000800Date20261002000000;
use OCA\Mcp\Migration\Version000800Date20261002010000;
use OCA\Mcp\Migration\Version001800Date20261228000000;
use OCA\Mcp\OAuth\Clients\Assertions\AssertionGrantLookup;
use OCA\Mcp\OAuth\Clients\Assertions\ClientAssertion;
use OCA\Mcp\OAuth\Clients\Assertions\ClientJwks;
use OCA\Mcp\OAuth\Clients\Assertions\RsaAssertionSignature;
use OCA\Mcp\OAuth\Clients\Assertions\TokenClientAuthentication;
use OCA\Mcp\OAuth\Clients\ClientMetadataFetcher;
use OCA\Mcp\OAuth\Tokens\TokenService;
use OCA\Mcp\Tests\Unit\SqliteDatabase;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\Http\Client\LocalServerException;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IMemcache;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\TestCase;

/** Exercises the real endpoint with a synthetic ChatGPT metadata document and freshly generated RSA keys. */
final class PrivateKeyJwtTest extends TestCase {
	private const CLIENT = 'https://chatgpt.com/oauth/client.json';
	private const JWKS = 'https://chatgpt.com/oauth/jwks.json';
	private const NOW = 1_000_000;
	private TokenEndpointRig $rig;
	private OpenSSLAsymmetricKey $key;
	private OpenSSLAsymmetricKey $replacement;
	private int $now = self::NOW;
	private int $downloads = 0;
	private array $documents = [];
	/** @var array<string,int> Temporary simulated HTTP status, or zero for a transport exception. */
	private array $remoteFailures = [];
	private array $cache = [];
	private ?Closure $duringJwksDownload = null;
	private ?Closure $afterCacheRead = null;
	private SqliteDatabase $database;

	/** @return void Initializes independent endpoint, clock, JWKS documents and replay storage. */
	protected function setUp(): void {
		$this->rig = new TokenEndpointRig($this);
		$this->key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$this->replacement = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$this->documents = [
			self::CLIENT => [
				'client_id' => self::CLIENT,
				'redirect_uris' => [TokenEndpointRig::REDIRECT],
				'token_endpoint_auth_method' => 'private_key_jwt',
				'token_endpoint_auth_methods_supported' => ['none', 'private_key_jwt'],
				'token_endpoint_auth_signing_alg' => 'RS256',
				'jwks_uri' => self::JWKS,
			],
			self::JWKS => ['keys' => [self::jwk($this->key, 'initial')]],
		];
		$this->database = new SqliteDatabase($this, [new Version000500Date20260930000000(), new Version000700Date20261001000000(),
			new Version000800Date20261002000000(), new Version000800Date20261002010000(), new Version001800Date20261228000000()]);
		$this->installAuthentication();
	}

	/**
	 * @param bool $allowLocal Simulates Nextcloud's global override.
	 * @return void
	 */
	private function installAuthentication(bool $allowLocal = false): void {
		$http = $this->createMock(IClientService::class);
		$client = $this->createMock(IClient::class);
		$http->method('newClient')->willReturn($client);
		$client->method('get')->willReturnCallback(function (string $url, array $options): IResponse {
			self::assertArrayHasKey($url, $this->documents);
			self::assertFalse($options['allow_redirects']);
			self::assertTrue($options['stream']);
			$this->downloads++;
			if ($url === self::JWKS && $this->duringJwksDownload !== null) {
				$callback = $this->duringJwksDownload;
				$this->duringJwksDownload = null;
				$callback();
			}
			$status = $this->remoteFailures[$url] ?? 200;
			if ($status === 0) {
				throw new LocalServerException('No DNS record found');
			}
			$stream = fopen('php://memory', 'w+');
			fwrite($stream, json_encode($this->documents[$url], JSON_THROW_ON_ERROR));
			rewind($stream);
			$response = $this->createMock(IResponse::class);
			$response->method('getStatusCode')->willReturn($status);
			$response->method('getHeader')->with('Content-Length')->willReturn('');
			$response->method('getBody')->willReturn($stream);
			return $response;
		});
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('createDistributed')->willReturnCallback(function (string $namespace): ICache {
			$cache = $this->createMock(IMemcache::class);
			$cache->method('get')->willReturnCallback(function (string $key) use ($namespace): mixed {
				[$value, $expires] = $this->cache[$namespace][$key] ?? [null, 0];
				if ($this->afterCacheRead !== null) {
					($this->afterCacheRead)($namespace, $key);
				}
				return $this->now < $expires ? $value : null;
			});
			$cache->method('set')->willReturnCallback(function (string $key, mixed $value, int $ttl) use ($namespace): bool {
				$this->cache[$namespace][$key] = [$value, $this->now + $ttl];
				return true;
			});
			$cache->method('add')->willReturnCallback(function (string $key, mixed $value, int $ttl) use ($namespace): bool {
				if (($this->cache[$namespace][$key][1] ?? 0) > $this->now) {
					return false;
				}
				$this->cache[$namespace][$key] = [$value, $this->now + $ttl];
				return true;
			});
			$cache->method('remove')->willReturnCallback(function (string $key) use ($namespace): bool {
				unset($this->cache[$namespace][$key]);
				return true;
			});
			return $cache;
		});
		$config = $this->createMock(IConfig::class);
		$config->method('getAppValue')->willReturn('chatgpt.com,claude.ai');
		$config->method('getSystemValueBool')->with('allow_local_remote_servers', false)->willReturn($allowLocal);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn (): int => $this->now);
		$writer = $this->createMock(PolicyWriter::class);
		$writer->method('underMutex')->willReturnCallback(fn (Closure $work): mixed => $this->database->dbal->transactional($work));
		$metadata = new ClientMetadataFetcher($http, $config, $factory);
		$this->rig->clientAuthentication = new TokenClientAuthentication($metadata, new ClientJwks($http, $factory, $metadata, new RsaAssertionSignature()),
			$this->rig->clients->mapper, new ClientAssertionMapper($this->database->connection()), $writer, $time, new AssertionGrantLookup($this->rig->store, $this->rig->hasher, $time));
	}

	/** @return void Signed grants stay bound to a fresh signature, including after key and refresh-token rotation. */
	public function testSignedGrantAndRotation(): void {
		$form = TokenEndpointRig::exchange($this->rig->code(self::CLIENT));
		$response = $this->rig->token($form + $this->assertion('seed'));
		self::assertSame(200, $response['status']);
		self::assertSame(2, $this->downloads);
		$refresh = ['grant_type' => 'refresh_token', 'client_id' => self::CLIENT, 'refresh_token' => $response['body']['refresh_token']];
		$this->assertInvalid($refresh);
		$this->assertInvalid($refresh + $this->assertion('seed'));
		$this->documents[self::JWKS] = ['keys' => [self::jwk($this->replacement, 'rotated')]];
		$response = $this->rig->token($refresh + $this->assertion('rotation', [
			'aud' => [TokenEndpointRig::RESOURCE . 'oauth/token'],
		], $this->replacement, 'rotated'));
		self::assertSame(200, $response['status']);
		self::assertSame(3, $this->downloads);
		$this->assertInvalid($refresh); // The spent record cannot trigger revocation without authentication.
		$refresh['refresh_token'] = $response['body']['refresh_token'];
		$this->assertInvalid($refresh);
		$this->assertInvalid($refresh + $this->assertion('retired'));
		self::assertSame(200, $this->rig->token($refresh + $this->assertion('renewed', [], $this->replacement, 'rotated'))['status']);
		self::assertSame(3, $this->downloads);
	}

	/** @return void Malformed assertions are throttled and the authorization code survives every rejection. */
	public function testInvalidAssertionsLeaveCodeUsable(): void {
		$form = TokenEndpointRig::exchange($this->rig->code(self::CLIENT));
		foreach ([
			$this->assertion('signature', [], $this->replacement),
			$this->assertion('aud', ['aud' => 'https://other.example.test/']),
			$this->assertion('exp', ['exp' => self::NOW - 1]),
			$this->assertion('duration', ['exp' => self::NOW + 3601]),
			$this->assertion('expiry-skew', ['exp' => self::NOW + 3661, 'iat' => self::NOW + 60]),
			$this->assertion('iat', ['iat' => self::NOW + 61]),
			$this->assertion('stale-iat', ['iat' => self::NOW - 3600]),
			['client_id' => 'other'] + $this->assertion('client-id'),
			$this->assertion('nbf', ['nbf' => self::NOW + 61]),
			$this->assertion('subject', ['sub' => 'other']),
			$this->assertion('missing-jti', ['jti' => null]),
			['client_assertion' => 'broken', 'client_assertion_type' => ClientAssertion::TYPE],
			['client_assertion_type' => ClientAssertion::TYPE],
		] as $assertion) {
			$this->assertInvalid($form + $assertion);
		}
		self::assertSame([], $this->database->dbal->fetchAllAssociative('SELECT * FROM mcp_oauth_assertions'));
		self::assertSame(200, $this->rig->token($form + $this->assertion('valid', ['nbf' => self::NOW + 60, 'iat' => self::NOW + 60, 'exp' => self::NOW + 3660]))['status']);
	}

	/** @return void Unadvertised algorithms, unknown key IDs and undersized RSA keys are refused. */
	public function testUnsupportedAlgorithmsAndKeysAreRejected(): void {
		$weak = openssl_pkey_new(['private_key_bits' => 1024, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$this->documents[self::JWKS]['keys'][] = self::jwk($weak, 'weak');
		$form = TokenEndpointRig::exchange($this->rig->code(self::CLIENT));
		foreach (['none', 'HS256', 'RS512'] as $algorithm) {
			$this->assertInvalid($form + $this->assertion($algorithm, algorithm: $algorithm));
		}
		$this->assertInvalid($form + $this->assertion('unknown-key', kid: 'unknown'));
		$this->assertInvalid($form + $this->assertion('weak-key', key: $weak, kid: 'weak'));
		self::assertSame(200, $this->rig->token($form + $this->assertion('valid'))['status']);
	}

	/** @return void The server never downloads keys from another host, even if it is also allowed for CIMD. */
	public function testCrossHostJwksIsRefusedAndPublicGrantStillWorks(): void {
		$this->documents[self::CLIENT]['jwks_uri'] = 'https://claude.ai/oauth/jwks.json';
		$form = TokenEndpointRig::exchange($this->rig->code(self::CLIENT)) + ['client_id' => self::CLIENT];
		$this->assertInvalid($form + $this->assertion('cross-host'));
		self::assertSame(1, $this->downloads);
		$response = $this->rig->token($form);
		self::assertSame(200, $response['status']);
		self::assertSame(200, $this->rig->token(['grant_type' => 'refresh_token', 'client_id' => self::CLIENT,
			'refresh_token' => $response['body']['refresh_token']])['status']);
	}

	/** @return void Inline JWKS works and an expired assertion ID can be reclaimed with a fresh expiry. */
	public function testInlineKeysAndExpiredHistory(): void {
		unset($this->documents[self::CLIENT]['jwks_uri']);
		$this->documents[self::CLIENT]['jwks'] = $this->documents[self::JWKS];
		$form = TokenEndpointRig::exchange($this->rig->code(self::CLIENT));
		self::assertSame(200, $this->rig->token($form + $this->assertion('short', ['exp' => self::NOW + 5]))['status']);
		$other = TokenEndpointRig::exchange($this->rig->code(self::CLIENT));
		$this->assertInvalid($other + $this->assertion('short'));
		$this->now += 5;
		self::assertSame(200, $this->rig->token($other + $this->assertion('short'))['status']);
		self::assertSame(1, $this->downloads);
	}

	/** @return void Signed authentication uses the same instance transport policy as CIMD. */
	public function testSignedExchangeWorksWithNextcloudLocalRemoteServersEnabled(): void {
		$this->installAuthentication(true);
		$form = TokenEndpointRig::exchange($this->rig->code(self::CLIENT));
		self::assertSame(200, $this->rig->token($form + $this->assertion('local-remote-enabled'))['status']);
		self::assertSame(2, $this->downloads);
	}

	/** Unknown or mismatched credentials cannot cause a network request. */
	public function testGrantPreflightRejectsMissingAndMismatchedCredentials(): void {
		$assertion = $this->assertion('missing-grant');
		foreach ([
			TokenEndpointRig::exchange('unknown-code'),
			TokenEndpointRig::exchange($this->rig->code()),
			['grant_type' => 'refresh_token', 'refresh_token' => 'unknown-refresh'],
		] as $form) {
			$response = $this->rig->token($form + $assertion);
			self::assertSame(400, $response['status']);
			self::assertSame('invalid_grant', $response['body']['error']);
			self::assertTrue($response['throttled']);
		}
		self::assertSame(0, $this->downloads);
		self::assertSame(200, $this->rig->token(TokenEndpointRig::exchange($this->rig->code(self::CLIENT)) + $assertion)['status']);
	}

	/** The ownership check includes spent refresh records, and authenticates before any replay effects. */
	public function testSpentRefreshReachesAuthenticationWithoutConsumingAnythingOnFailure(): void {
		$grant = $this->rig->token(TokenEndpointRig::exchange($this->rig->code(self::CLIENT))
			+ $this->assertion('spent-start'));
		self::assertSame(200, $grant['status']);
		$refresh = ['grant_type' => 'refresh_token', 'refresh_token' => $grant['body']['refresh_token']];
		$rotated = $this->rig->token($refresh + $this->assertion('spent-rotate'));
		self::assertSame(200, $rotated['status']);
		$this->remoteFailures[self::JWKS] = 503;
		$this->assertUnavailable($refresh + $this->assertion('spent-failure', kid: 'missing'));
		$refresh['refresh_token'] = $rotated['body']['refresh_token'];
		self::assertSame(200, $this->rig->token($refresh + $this->assertion('still-active'))['status']);
	}

	/** Expired active and spent refreshes are refused before any metadata download. */
	public function testExpiredActiveAndSpentRefreshesCannotFetchKeys(): void {
		$grant = $this->rig->token(TokenEndpointRig::exchange($this->rig->code(self::CLIENT))
			+ $this->assertion('expiry-start'));
		self::assertSame(200, $grant['status']);
		$spent = $grant['body']['refresh_token'];
		$rotated = $this->rig->token(['grant_type' => 'refresh_token', 'refresh_token' => $spent]
			+ $this->assertion('expiry-rotate'));
		self::assertSame(200, $rotated['status']);

		$this->now += TokenService::REFRESH_TTL + 1;
		$this->downloads = 0;
		foreach ([$spent, $rotated['body']['refresh_token']] as $index => $refresh) {
			$response = $this->rig->token(['grant_type' => 'refresh_token', 'refresh_token' => $refresh]
				+ $this->assertion('expired-refresh-' . $index));
			self::assertSame(400, $response['status']);
			self::assertSame('invalid_grant', $response['body']['error']);
			self::assertTrue($response['throttled']);
		}
		self::assertSame(0, $this->downloads);
	}

	/** @return void CIMD DNS failure and its cached failure leave the original code and assertion usable. */
	public function testCimdDnsFailureThenRecovery(): void {
		$form = TokenEndpointRig::exchange($this->rig->code(self::CLIENT)) + $this->assertion('cimd-timeout');
		$this->remoteFailures[self::CLIENT] = 0;
		$this->assertUnavailable($form);
		unset($this->remoteFailures[self::CLIENT]);
		$this->assertUnavailable($form);
		self::assertSame(1, $this->downloads);
		$this->now += 30;
		self::assertSame(200, $this->rig->token($form)['status']);
		self::assertSame(3, $this->downloads);
	}

	/** @return void A stale key set and remote 403 leave the refresh token and assertion usable. */
	public function testJwksFailureDuringRotationThenRecovery(): void {
		$exchange = TokenEndpointRig::exchange($this->rig->code(self::CLIENT)) + $this->assertion('initial');
		$grant = $this->rig->token($exchange);
		self::assertSame(200, $grant['status']);
		$form = ['grant_type' => 'refresh_token', 'refresh_token' => $grant['body']['refresh_token']]
			+ $this->assertion('rotation-retry', [], $this->replacement, 'rotated');
		$this->remoteFailures[self::JWKS] = 403;
		$this->assertUnavailable($form);
		unset($this->remoteFailures[self::JWKS]);
		$this->assertUnavailable($form);
		self::assertSame(3, $this->downloads);
		$this->documents[self::JWKS] = ['keys' => [self::jwk($this->replacement, 'rotated')]];
		$this->now += 30;
		self::assertSame(200, $this->rig->token($form)['status']);
		self::assertSame(4, $this->downloads);
	}

	/** Only one request downloads a rotated key set, even when two valid grants need it simultaneously. */
	public function testConcurrentKeyRefreshUsesOneDownload(): void {
		$initial = TokenEndpointRig::exchange($this->rig->code(self::CLIENT)) + $this->assertion('concurrent-start');
		self::assertSame(200, $this->rig->token($initial)['status']);
		$this->documents[self::JWKS] = ['keys' => [self::jwk($this->replacement, 'rotated')]];
		$first = TokenEndpointRig::exchange($this->rig->code(self::CLIENT))
			+ $this->assertion('concurrent-first', [], $this->replacement, 'rotated');
		$second = TokenEndpointRig::exchange($this->rig->code(self::CLIENT))
			+ $this->assertion('concurrent-second', [], $this->replacement, 'rotated');
		$this->duringJwksDownload = fn () => $this->assertUnavailable($second, 2);
		self::assertSame(200, $this->rig->token($first)['status']);
		self::assertSame(200, $this->rig->token($second)['status']);
		self::assertSame(3, $this->downloads);
	}

	/** A second request can see a cache miss just before the first request publishes the initial keys. */
	public function testInitialKeyFetchFinishesBetweenCacheAndMarkerReads(): void {
		$namespace = 'mcp_oauth_jwks';
		$key = hash('sha256', self::JWKS);
		$recent = 'recent-' . $key;
		$this->cache[$namespace][$recent] = ['loading', self::NOW + 30];

		$reads = 0;
		$this->afterCacheRead = function (string $cache, string $entry) use ($namespace, $key, $recent, &$reads): void {
			if ($cache === $namespace && $entry === $key && ++$reads === 2) {
				$this->cache[$namespace][$key] = [$this->documents[self::JWKS]['keys'], self::NOW + 300];
				unset($this->cache[$namespace][$recent]);
			}
		};
		$form = TokenEndpointRig::exchange($this->rig->code(self::CLIENT)) + $this->assertion('initial-fetch-race');
		$this->assertUnavailable($form, 2);
		self::assertSame(200, $this->rig->token($form)['status']);
		self::assertSame(1, $this->downloads, 'only the CIMD document was fetched by these requests');
	}

	/** @return void Server error responses also produce a retryable error. */
	public function testCimdHttpFailureIsRetryable(): void {
		$this->remoteFailures[self::CLIENT] = 503;
		$this->assertUnavailable(TokenEndpointRig::exchange($this->rig->code(self::CLIENT)) + $this->assertion('cimd-503'));
	}

	/**
	 * @param array<string,mixed> $form Request.
	 * @param int $retryAfter Expected retry delay in seconds.
	 * @return void Checks the retry status and absence of throttling.
	 */
	private function assertUnavailable(array $form, int $retryAfter = 30): void {
		$response = $this->rig->token($form);
		self::assertSame(503, $response['status']);
		self::assertSame('temporarily_unavailable', $response['body']['error']);
		self::assertFalse($response['throttled']);
		self::assertSame((string)$retryAfter, $response['retryAfter']);
	}

	/**
	 * @param array<string,mixed> $form Request.
	 * @return void Checks the uniform token endpoint error.
	 */
	private function assertInvalid(array $form): void {
		$response = $this->rig->token($form);
		self::assertSame(401, $response['status']);
		self::assertSame('invalid_client', $response['body']['error']);
		self::assertTrue($response['throttled']);
	}

	/**
	 * @param string $id Assertion ID.
	 * @param array<string,mixed> $claims Claim overrides.
	 * @param OpenSSLAsymmetricKey|null $key Signing key.
	 * @param string $kid Key ID.
	 * @param string $algorithm Algorithm in the header.
	 * @return array<string,string> Standard token form parameters.
	 */
	private function assertion(string $id, array $claims = [], ?OpenSSLAsymmetricKey $key = null,
		string $kid = 'initial', string $algorithm = 'RS256'): array {
		$encode = static fn (array $data): string => self::base64url(json_encode($data, JSON_THROW_ON_ERROR));
		$input = $encode(['typ' => 'JWT', 'alg' => $algorithm, 'kid' => $kid]) . '.' . $encode($claims + [
			'iss' => self::CLIENT, 'sub' => self::CLIENT, 'aud' => rtrim(TokenEndpointRig::RESOURCE, '/'),
			'iat' => $this->now, 'exp' => $this->now + 120, 'jti' => $id,
		]);
		$signature = '';
		if ($algorithm === 'HS256') {
			$signature = hash_hmac('sha256', $input, openssl_pkey_get_details($this->key)['key'], true);
		} elseif ($algorithm !== 'none') {
			self::assertTrue(openssl_sign($input, $signature, $key ?? $this->key,
				$algorithm === 'RS512' ? OPENSSL_ALGO_SHA512 : OPENSSL_ALGO_SHA256));
		}
		return ['client_assertion_type' => ClientAssertion::TYPE, 'client_assertion' => $input . '.' . self::base64url($signature)];
	}

	/**
	 * @param OpenSSLAsymmetricKey $key Test key.
	 * @param string $kid Key ID.
	 * @return array<string,string> Public JWK.
	 */
	private static function jwk(OpenSSLAsymmetricKey $key, string $kid): array {
		$details = openssl_pkey_get_details($key);
		return ['kty' => 'RSA', 'kid' => $kid, 'alg' => 'RS256', 'use' => 'sig',
			'n' => self::base64url($details['rsa']['n']), 'e' => self::base64url($details['rsa']['e'])];
	}

	/**
	 * @param string $bytes Bytes.
	 * @return string Unpadded base64url.
	 */
	private static function base64url(string $bytes): string {
		return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
	}
}
