<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\OAuth;

use OCA\Mcp\Tests\Integration\Support\Http;
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
use OCA\Mcp\Tests\Integration\Support\{Credential, McpClient};
use OCP\Files\IRootFolder;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCP\Server;

/** Issue #13: real rendered consent, session cookies, CSRF and an administrator's external callback. */
final class ConsentHttpTest extends OAuthAccountTestCase {

	public function testRemoteAppPasswordRequiresBasicAndDiscoveryIsPublic(): void {
		Server::get(GrantPolicy::class)->setConnected($this->uid, true);
		$url = Http::BASE . '/index.php/apps/mcp/';
		$basic = LoginFactory::basic($this->uid)->authorization();
		$headers = ['Content-Type: application/json', 'Accept: application/json, text/event-stream'];
		$message = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], JSON_THROW_ON_ERROR);
		$this->assertSame(200, Http::request('POST', $url, [...$headers, 'Authorization: ' . $basic], $message)['status']);
		[, $password] = explode(':', base64_decode(substr($basic, 6)), 2);
		$bearer = Http::request('POST', $url, [...$headers, 'Authorization: Bearer ' . $password], $message);
		$this->assertSame(200, $bearer['status'], 'Nextcloud also authenticates its own app passwords as Bearer');
		$initialize = json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'initialize', 'params' => [
			'protocolVersion' => '2025-06-18', 'capabilities' => (object)[],
			'clientInfo' => ['name' => 'Mistral compatibility proof', 'version' => '1'],
		]], JSON_THROW_ON_ERROR);
		foreach ([$basic, 'Bearer ' . $password] as $credential) {
			$handshake = Http::request('POST', $url, [...$headers, 'Authorization: ' . $credential], $initialize);
			$this->assertSame(200, $handshake['status']);
			$this->assertArrayHasKey('result', json_decode($handshake['body'], true));
		}
		$anonymous = Http::request('POST', $url, $headers, $message);
		$this->assertSame(401, $anonymous['status']);
		$this->assertStringContainsString('resource_metadata=', $anonymous['headers']);
		$this->assertSame(403, Http::request('POST', $url,
			[...$headers, 'Authorization: ' . $basic, 'Origin: https://chat.mistral.ai'], $message)['status']);
		$this->assertSame(406, Http::request('POST', $url,
			['Content-Type: application/json', 'Accept: application/json', 'Authorization: ' . $basic], $message)['status']);
		$metadata = Http::request('GET', $url . '.well-known/oauth-protected-resource');
		$this->assertSame(200, $metadata['status']);
		$this->assertSame($url, json_decode($metadata['body'], true)['resource']);
		$server = Http::request('GET', $url . '.well-known/oauth-authorization-server');
		$this->assertSame(200, $server['status']);
		$this->assertArrayNotHasKey('registration_endpoint', json_decode($server['body'], true));
	}

	/**
	 * Real cookie login, CSRF, PKCE, replay refusal and Bearer lifecycle through the reusable fixture session.
	 * @return void
	 */
	public function testConsentReturnsToTheExternalClientAndRejectsReplay(): void {
		$session = new \OCA\Mcp\Tests\Integration\Support\OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$tokens = $session->authorize();
			$this->bearerLifecycle($tokens, $session->clientId(), $session->csrf(), $session);
			$session->assertConsentCannotReplay();
		} catch (\Throwable $error) {
			$failure = $error;
			throw $error;
		} finally {
			$session->close($failure);
		}
	}

	/**
	 * Real OAuth Bearer: initialize, rotate, preview/confirm Files, revoke by personal HTTP API, then 401.
	 * @param array<string,mixed> $tokens Tokens obtained from the local public OAuth endpoint.
	 * @param string $clientId Client bound by rendered consent.
	 * @param string $csrf Cookie-session CSRF token for personal connection management.
	 * @param \OCA\Mcp\Tests\Integration\Support\OAuthConsentSession $session Local cookie browser fixture.
	 * @return void
	 */
	private function bearerLifecycle(array $tokens, string $clientId, string $csrf, \OCA\Mcp\Tests\Integration\Support\OAuthConsentSession $session): void {
		$endpoint = Http::BASE . '/index.php/apps/mcp/';
		$old = new McpClient(Credential::bearer($this->uid, $tokens['access_token']));
		$this->assertSame(200, $old->listStatus());
		$initialize = Http::request('POST', $endpoint, [
			'Authorization: Bearer ' . $tokens['access_token'],
			'Content-Type: application/json', 'Accept: application/json, text/event-stream',
		], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
			'protocolVersion' => '2025-06-18', 'capabilities' => (object)[],
			'clientInfo' => ['name' => 'OAuth lifecycle proof', 'version' => '1'],
		]], JSON_THROW_ON_ERROR));
		$this->assertSame(200, $initialize['status']);
		$this->assertArrayHasKey('result', json_decode($initialize['body'], true));

		$refresh = Http::request('POST', $endpoint . 'oauth/token',
			['Content-Type: application/x-www-form-urlencoded'], http_build_query([
				'grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $clientId,
			]));
		$this->assertSame(200, $refresh['status'], 'OAuth refresh must succeed without printing token material');
		$rotated = json_decode($refresh['body'], true, 512, JSON_THROW_ON_ERROR);
		$this->assertTrue($tokens['access_token'] !== $rotated['access_token']);
		$this->assertTrue($tokens['refresh_token'] !== $rotated['refresh_token']);
		$this->assertSame(401, $old->listStatus(), 'Rotation removes the previous access token');
		$mcp = new McpClient(Credential::bearer($this->uid, $rotated['access_token']));
		$this->assertSame(200, $mcp->listStatus());

		Server::get(GrantPolicy::class)->setGrant($this->uid, 'files', 'create', true);
		$folder = Server::get(IRootFolder::class)->getUserFolder($this->uid);
		$name = 'oauth-lifecycle-' . bin2hex(random_bytes(6)) . '.txt';
		$arguments = ['path' => '/' . $name, 'content' => 'OAuth confirmed write'];
		$preview = $mcp->tool('files_create', $arguments);
		$this->assertTrue($preview->ok(), $preview->describe());
		$this->assertFalse($folder->nodeExists($name), 'Preview must not write');
		$written = $mcp->write('files_create', $arguments);
		$this->assertTrue($written->ok(), $written->describe());
		$this->assertSame('OAuth confirmed write', $folder->get($name)->getContent());

		$connections = $session->request('GET', $endpoint . 'api/my/connections', null, ['requesttoken: ' . $csrf]);
		$this->assertSame(200, $connections['status']);
		$rows = json_decode($connections['body'], true, 512, JSON_THROW_ON_ERROR)['connections'];
		$this->assertCount(1, $rows);
		$this->assertSame($clientId, $rows[0]['client']['id']);
		$revoked = $session->request('DELETE', $endpoint . 'api/my/connections/' . $rows[0]['id'], null, ['requesttoken: ' . $csrf]);
		$this->assertSame(200, $revoked['status']);
		$this->assertSame(['revoked' => true], json_decode($revoked['body'], true));
		$refused = Http::request('POST', $endpoint, [
			'Authorization: Bearer ' . $rotated['access_token'],
			'Content-Type: application/json', 'Accept: application/json, text/event-stream',
		], json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], JSON_THROW_ON_ERROR));
		$this->assertSame(401, $refused['status']);
		$this->assertStringContainsString('resource_metadata=', $refused['headers']);
		$refreshRefused = Http::request('POST', $endpoint . 'oauth/token',
			['Content-Type: application/x-www-form-urlencoded'], http_build_query([
				'grant_type' => 'refresh_token', 'refresh_token' => $rotated['refresh_token'], 'client_id' => $clientId,
			]));
		$this->assertSame(400, $refreshRefused['status']);
		$this->assertSame('invalid_grant', json_decode($refreshRefused['body'], true)['error']);
	}

}
