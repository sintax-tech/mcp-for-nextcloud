<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Support;

use OCA\Mcp\Db\OAuthClientsMapper;
use OCA\Mcp\Db\PolicyStateMapper;
use OCA\Mcp\OAuth\Clients\CustomClient;
use OCA\Mcp\OAuth\Clients\OAuthClientsService;
use OCP\IUser;
use OCP\Server;
use PHPUnit\Framework\Assert;

/** Cookie login and public OAuth/PKCE endpoints for disposable local fixture users, never direct token issuance. */
final class OAuthConsentSession {
	/** @var \CurlHandle Cookie jar retained only for this fixture session. */
	private \CurlHandle $browser;
	/** @var list<array<string,mixed>>|null Original custom-client configuration to restore. */
	private ?array $saved = null;
	/** @var string Public fixture client identifier returned by registration. */
	private string $client = '';
	/** @var string Session CSRF token held only in memory. */
	private string $csrf = '';
	/** @var array<string,string> Consumed consent form, reused only to test rejection. */
	private array $post = [];
	/** @var string Local authorize endpoint used by this one consent request. */
	private string $authorizeUrl = '';

	/**
	 * @param IUser $user Disposable fixture account; its login password is set only for this local scene.
	 * @param string $verifier PKCE verifier held only in memory.
	 * @param string $challenge Its S256 challenge.
	 */
	public function __construct(private IUser $user, private string $verifier, private string $challenge) {
	}

	/**
	 * A cookie session with real login and CSRF checks; redirects are never followed outside the local fixture.
	 * @param string $method HTTP method.
	 * @param string $url Local fixture URL.
	 * @param array<string,string>|null $form URL-encoded fields, or null.
	 * @param list<string> $headers Additional request headers.
	 * @return array{status:int,headers:string,body:string} Native HTTP response.
	 * @throws \InvalidArgumentException When the caller tries to leave the local fixture instance.
	 */
	public function request(string $method, string $url, ?array $form = null, array $headers = []): array {
		if (!str_starts_with($url, Http::BASE . '/')) {
			throw new \InvalidArgumentException('OAuth fixture requests stay on the local Nextcloud instance');
		}
		curl_setopt_array($this->browser, [CURLOPT_URL => $url, CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_POSTFIELDS => $form === null ? null : http_build_query($form),
			CURLOPT_HTTPHEADER => [...($form === null ? ['Accept: text/html'] : ['Accept: text/html', 'Origin: http://localhost', 'Content-Type: application/x-www-form-urlencoded']), ...$headers]]);
		$raw = curl_exec($this->browser);
		Assert::assertIsString($raw);
		$size = curl_getinfo($this->browser, CURLINFO_HEADER_SIZE);
		return ['status' => curl_getinfo($this->browser, CURLINFO_RESPONSE_CODE),
			'headers' => substr($raw, 0, $size), 'body' => substr($raw, $size)];
	}

	/**
	 * @param string $html Consent HTML.
	 * @param string $name Form field.
	 * @return string Nonempty native field.
	 */
	private function field(string $html, string $name): string {
		$dom = new \DOMDocument();
		@$dom->loadHTML($html);
		$value = (new \DOMXPath($dom))->evaluate('string(//input[@name="' . $name . '"]/@value)');
		Assert::assertNotSame('', $value, $name . ' must be rendered');
		return $value;
	}
	/**
	 * Reuse the rendered-consent proof, including bad CSRF, exact callback/state/issuer and token exchange.
	 * @return array<string,mixed> OAuth tokens for the caller's MCP client; never persist or print them.
	 */
	public function authorize(): array {
		$this->browser = curl_init();
		curl_setopt_array($this->browser, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
			CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEFILE => '']);
		$password = bin2hex(random_bytes(24));
		$this->user->setPassword($password);
		$login = $this->request('GET', Http::BASE . '/index.php/login');
		// Nextcloud's login form is rendered by Vue; the shared request token is on the head element.
		preg_match('/data-requesttoken="([^"]+)"/', $login['body'], $token);
		$login = $this->request('POST', Http::BASE . '/index.php/login', ['user' => $this->user->getUID(),
			'password' => $password, 'requesttoken' => html_entity_decode($token[1], ENT_QUOTES)]);
		Assert::assertSame(303, $login['status'], 'Fixture login must succeed');
		preg_match('/^Location: (.+)$/mi', $login['headers'], $loginLocation);
		Assert::assertStringNotContainsString('/login', $loginLocation[1]);
		$mapper = Server::get(OAuthClientsMapper::class);
		$this->saved = array_map(static fn (array $c): array => array_diff_key($c, ['gen' => 1]), CustomClient::clients($mapper));
		Assert::assertSame([], array_filter($this->saved, static fn (array $client): bool => $client['name'] === 'Mistral HTTP proof'), 'leftover fixture client');
		$service = Server::get(OAuthClientsService::class);
		$service->update(Server::get(PolicyStateMapper::class)->state()['revision'], null, null,
			[...$this->saved, ['name' => 'Mistral HTTP proof', 'enabled' => true, 'redirectUris' => ['https://chat.mistral.ai/oauth/callback']]]);
		$redirect = 'https://chat.mistral.ai/oauth/callback';
		$client = array_values(array_filter(CustomClient::clients(Server::get(OAuthClientsMapper::class)), static fn (array $c): bool => $c['name'] === 'Mistral HTTP proof'))[0];
		$url = Http::BASE . '/index.php/apps/mcp/oauth/authorize';
		$page = $this->request('GET', $url . '?' . http_build_query([
			'client_id' => CustomClient::clientId($client['id']), 'redirect_uri' => $redirect,
			'response_type' => 'code', 'code_challenge_method' => 'S256', 'code_challenge' => $this->challenge,
			'state' => 'mistral-proof', 'scope' => 'mcp',
		]));
		Assert::assertSame(200, $page['status']);
		$fields = [];
		foreach (['pending', 'requesttoken'] as $name) {
			$fields[$name] = $this->field($page['body'], $name);
		}
		$post = $fields + ['decision' => 'allow'];
		$invalidCsrf = $this->request('POST', $url, array_replace($post, ['requesttoken' => 'invalid']));
		Assert::assertSame(412, $invalidCsrf['status'], 'the consent still requires a valid CSRF token');
		$response = $this->request('POST', $url, $post);
		Assert::assertSame(200, $response['status'], 'Consent must render the client callback');
		$this->csrf = $fields['requesttoken'];
		$dom = new \DOMDocument();
		@$dom->loadHTML($response['body']);
		$xpath = new \DOMXPath($dom);
		$target = $xpath->evaluate('string(//a/@href)');
		Assert::assertTrue('0;url=' . $target === $xpath->evaluate('string(//meta[@http-equiv="refresh"]/@content)'), 'Callback link and refresh must match');
		Assert::assertTrue(str_starts_with($target, $redirect . '?'), 'Callback must use the configured redirect');
		parse_str((string)parse_url($target, PHP_URL_QUERY), $query);
		Assert::assertSame('mistral-proof', $query['state']);
		Assert::assertNotEmpty($query['code']);
		Assert::assertSame('http://localhost/index.php/apps/mcp', $query['iss']);
		Assert::assertTrue(str_contains($response['headers'], 'Cache-Control: no-store'), 'Callback must not be cached');
		Assert::assertTrue(str_contains($response['headers'], 'Referrer-Policy: no-referrer'), 'Callback must not leak a referrer');
		Assert::assertFalse(str_contains($page['headers'], 'https://chat.mistral.ai'), 'The consent page must not redirect before approval');
		$token = Http::request('POST', Http::BASE . '/index.php/apps/mcp/oauth/token',
			['Content-Type: application/x-www-form-urlencoded'], http_build_query([
				'grant_type' => 'authorization_code', 'code' => $query['code'], 'code_verifier' => $this->verifier,
				'client_id' => CustomClient::clientId($client['id']), 'redirect_uri' => $redirect,
			]));
		Assert::assertSame(200, $token['status'], 'OAuth token exchange must succeed');
		$body = json_decode($token['body'], true, 512, JSON_THROW_ON_ERROR);
		Assert::assertNotEmpty($body['access_token']);
		$this->client = CustomClient::clientId($client['id']);
		$this->csrf = $fields['requesttoken'];
		$this->post = $post;
		$this->authorizeUrl = $url;
		return $body;
	}

	/**
	 * @param array<string,mixed> $tokens Tokens obtained from authorize(), retained only in memory.
	 * @return McpClient Bearer client after its real initialize handshake.
	 */
	public function mcp(array $tokens): McpClient {
		$reply = Http::request('POST', Http::BASE . '/index.php/apps/mcp/', [
			'Authorization: Bearer ' . $tokens['access_token'], 'Content-Type: application/json', 'Accept: application/json, text/event-stream',
		], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
			'protocolVersion' => '2025-06-18', 'capabilities' => (object)[],
			'clientInfo' => ['name' => 'Q3 local HTTP OAuth proof', 'version' => '1'],
		]], JSON_THROW_ON_ERROR));
		Assert::assertSame(200, $reply['status']);
		Assert::assertArrayHasKey('result', json_decode($reply['body'], true, flags: JSON_THROW_ON_ERROR));
		return new McpClient(Credential::bearer($this->user->getUID(), $tokens['access_token']));
	}

	/** @return string Client id admitted by the real consent form. */
	public function clientId(): string {
		return $this->client;
	}

	/** @return string Session CSRF token, kept in memory for the personal connection endpoint. */
	public function csrf(): string {
		return $this->csrf;
	}

	/** @return void Replaying an already consumed form cannot mint another authorization code. */
	public function assertConsentCannotReplay(): void {
		$replay = $this->request('POST', $this->authorizeUrl, $this->post);
		Assert::assertStringContainsString('The authorization request expired.', $replay['body']);
	}

	/**
	 * Revoke remaining connections, then independently restore clients; cleanup never replaces an in-flight test error.
	 * @param \Throwable|null $previous Original scenario failure, which the caller is already propagating.
	 * @return void Each cleanup failure is recorded by class/code only, without response bodies, cookies or tokens.
	 * @throws \Throwable The first cleanup failure when the scenario itself succeeded.
	 */
	public function close(?\Throwable $previous = null): void {
		$failure = null;
		try {
			if ($this->csrf !== '') {
				$base = Http::BASE . '/index.php/apps/mcp/api/my/connections';
				$list = $this->request('GET', $base, null, ['requesttoken: ' . $this->csrf]);
				Assert::assertSame(200, $list['status']);
				$connections = json_decode($list['body'], true, flags: JSON_THROW_ON_ERROR)['connections'];
				foreach ($connections as $connection) {
					$reply = $this->request('DELETE', $base . '/' . $connection['id'], null, ['requesttoken: ' . $this->csrf]);
					Assert::assertSame(200, $reply['status']);
				}
			}
		} catch (\Throwable $error) {
			$failure = $error;
			$this->recordCleanupFailure('connections', $error);
		}
		try {
			if ($this->saved !== null) {
				Server::get(OAuthClientsService::class)->update(Server::get(PolicyStateMapper::class)->state()['revision'], null, null, $this->saved);
			}
		} catch (\Throwable $error) {
			$failure ??= $error;
			$this->recordCleanupFailure('clients', $error);
		} finally {
			$this->saved = null;
			$this->csrf = '';
			unset($this->browser);
		}
		if ($previous === null && $failure !== null) {
			throw $failure;
		}
	}

	/** @param string $phase Independent cleanup phase. @param \Throwable $error Failure whose message may contain secrets. @return void */
	private function recordCleanupFailure(string $phase, \Throwable $error): void {
		$line = sprintf("[Q3 OAuth cleanup] phase=%s class=%s code=%s\n", $phase, $error::class, (string)$error->getCode());
		if (@file_put_contents('/tmp/mcp-it-observations.txt', $line, FILE_APPEND) === false) {
			error_log($line);
		}
	}
}
