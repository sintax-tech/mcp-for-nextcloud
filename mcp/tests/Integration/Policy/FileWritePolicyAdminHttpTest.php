<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Policy;

use OCA\Mcp\Access\FileTypes\FileWritePolicy;
use OCA\Mcp\Tests\Integration\Fixtures;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\Http;
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
use OCP\IAppConfig;
use OCP\Server;

/** Real Apache/framework admin, authentication, CSRF and typed configuration recovery. */
final class FileWritePolicyAdminHttpTest extends IntegrationTestCase {
	use \OCA\Mcp\Tests\Integration\Support\AdminWebSession;

	/**
	 * @param string $uid Fixture account.
	 * @return list<string> Official app-password credentials, session cookies and a CSRF token.
	 */
	private function session(string $uid): array {
		if ($uid === 'admin') {
			return $this->adminSession();
		}
		$auth = 'Authorization: ' . LoginFactory::basic($uid)->authorization();
		$response = Http::request('GET', Http::BASE . '/index.php/csrftoken', [$auth, 'Accept: application/json']);
		self::assertSame(200, $response['status']);
		preg_match_all('/^Set-Cookie:\s*([^=;\s]+=[^;\r\n]*)/mi', $response['headers'], $cookies);
		return [$auth, 'Cookie: ' . implode('; ', $cookies[1]), 'requesttoken: ' . json_decode($response['body'], true)['token']];
	}

	/**
	 * @param string $method HTTP verb.
	 * @param list<string> $session Request credentials.
	 * @param array<string, mixed>|null $body Complete policy or invalid input.
	 * @return array{status:int, headers:string, body:string} Raw response to assert middleware outcomes.
	 */
	private function request(string $method, array $session, ?array $body = null): array {
		return Http::request($method, Http::BASE . '/index.php/apps/mcp/api/file-write-policy',
			[...$session, 'Accept: application/json', 'Content-Type: application/json'],
			$body === null ? null : json_encode($body, JSON_THROW_ON_ERROR));
	}

	/** Restore fixture absence, including after an assertion failure. */
	protected function tearDown(): void {
		Server::get(IAppConfig::class)->deleteKey('mcp', FileWritePolicy::KEY);
		Server::get(IAppConfig::class)->clearCache(false);
		parent::tearDown();
	}

	/** Default, canonical save, invalid input preserving data, and D9 repair through actual HTTP. */
	public function testAdminCanSaveReadAndRecoverWithoutOcc(): void {
		$session = $this->session('admin');
		$initial = $this->request('GET', $session);
		self::assertSame(200, $initial['status'], $initial['body']);
		self::assertSame(FileWritePolicy::defaults(), json_decode($initial['body'], true));
		$body = ['mode' => 'allowlist', 'extensions' => ".TXT,md\n", 'allowExtensionless' => true];
		$saved = $this->request('PUT', $session, $body);
		self::assertSame(200, $saved['status'], $saved['body']);
		self::assertSame(['md', 'txt'], json_decode($saved['body'], true)['extensions']);
		self::assertSame($saved['body'], $this->request('GET', $session)['body']);
		$bad = $this->request('PUT', $session, array_replace($body, ['extensions' => '*.txt']));
		self::assertSame(400, $bad['status'], $bad['body']);
		self::assertSame($saved['body'], $this->request('GET', $session)['body']);
		$config = Server::get(IAppConfig::class);
		$config->deleteKey('mcp', FileWritePolicy::KEY);
		$config->setValueInt('mcp', FileWritePolicy::KEY, 7, false);
		self::assertSame(503, $this->request('GET', $session)['status']);
		$off = $this->request('PUT', $session, ['mode' => 'off', 'extensions' => [], 'allowExtensionless' => false]);
		self::assertSame(200, $off['status'], $off['body']);
		self::assertSame(FileWritePolicy::defaults(), json_decode($off['body'], true));
		self::assertSame($off['body'], $this->request('GET', $session)['body']);
	}

	/** Anonymous and ordinary users cannot read or change settings; forged CSRF cannot save. */
	public function testAuthenticationAdminAndCsrfAreEnforcedByCore(): void {
		$body = ['mode' => 'allowlist', 'extensions' => ['txt'], 'allowExtensionless' => false];
		$ordinary = $this->session(Fixtures::ALICE);
		foreach (['GET', 'PUT'] as $method) {
			$anonymous = $this->request($method, [], $method === 'PUT' ? $body : null);
			self::assertContains($anonymous['status'], [401, 403], $anonymous['body']);
			self::assertSame(403, $this->request($method, $ordinary, $method === 'PUT' ? $body : null)['status']);
		}
		$admin = $this->session('admin');
		$admin[1] = 'requesttoken: invalid';
		self::assertSame(412, $this->request('PUT', $admin, $body)['status']);
		$config = Server::get(IAppConfig::class);
		$config->clearCache(false);
		self::assertFalse($config->hasKey('mcp', FileWritePolicy::KEY, null));
	}
}
