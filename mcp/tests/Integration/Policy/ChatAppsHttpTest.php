<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Policy;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Apps\{ChatAppResources, ChatAppsNegotiation, ChatAppsSetting};
use OCA\Mcp\Mcp\Protocol\McpProtocol;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\{AdminWebSession, Credential, Http, LoginFactory, NativeAppConfigSnapshot};
use OCP\{IAppConfig, IConfig, IUserManager, Server};

/** The authenticated MCP route serves the branded view and follows the admin switch on the next request. */
final class ChatAppsHttpTest extends IntegrationTestCase {
	use AdminWebSession;

	/** Exercise negotiation and the installed resource through real Nextcloud HTTP. */
	public function testServingTheViewFollowsTheAdminAndThemingSettings(): void {
		$config = Server::get(IAppConfig::class);
		$legacy = Server::get(IConfig::class);
		$theme = new NativeAppConfigSnapshot($config, $legacy, 'theming');
		$mcp = new NativeAppConfigSnapshot($config, $legacy, 'mcp');
		$uid = 'mcp-it-chat-' . bin2hex(random_bytes(5));
		$user = Server::get(IUserManager::class)->createUser($uid, bin2hex(random_bytes(24)));
		try {
			$policy = Server::get(GrantPolicy::class);
			$policy->setGlobalEnabled(true);
			$policy->setEligible($uid, true);
			$policy->setConnected($uid, true);
			$config->deleteKey('mcp', ChatAppsSetting::CONFIG_KEY);
			$config->setValueString('theming', 'name', 'MCP chat integration cloud');
			$config->setValueString('theming', 'primary_color', '#ffeb3b');
			$client = LoginFactory::bearer($uid);

			$untagged = $this->mcp('tools/list', [], $client, false)['result']['tools'];
			self::assertArrayNotHasKey('_meta', $untagged[0]);
			$tools = $this->mcp('tools/list', [], $client)['result']['tools'];
			self::assertSame(ChatAppResources::STATUS_URI, $tools[0]['_meta']['ui']['resourceUri']);
			self::assertSame(['resourceUri' => ChatAppResources::FILES_URI, 'visibility' => ['model', 'app']],
				array_column($tools, null, 'name')['files_list']['_meta']['ui']);
			$view = $this->mcp('resources/read', ['uri' => ChatAppResources::STATUS_URI], $client)['result']['contents'][0];
			self::assertSame(ChatAppsNegotiation::MIME, $view['mimeType']);
			self::assertSame([], $view['_meta']['ui']['csp']['connectDomains']);
			self::assertStringContainsString('MCP chat integration cloud', $view['text']);
			self::assertStringContainsString('#ffeb3b', $view['text']);

			$admin = Http::request('PUT', Http::BASE . '/index.php/apps/mcp/api/chat-apps',
				[...$this->adminSession(), 'Content-Type: application/json', 'Accept: application/json'],
				'{"enabled":false}');
			self::assertSame(200, $admin['status']);
			self::assertSame(['enabled' => false], json_decode($admin['body'], true, flags: JSON_THROW_ON_ERROR));
			$tools = $this->mcp('tools/list', [], $client)['result']['tools'];
			self::assertArrayNotHasKey('_meta', $tools[0]);
			$refusal = $this->mcp('resources/read', ['uri' => ChatAppResources::STATUS_URI], $client);
			self::assertSame(-32602, $refusal['error']['code']);
			$status = $this->mcp('tools/call', ['name' => 'mcp_status'], $client)['result'];
			self::assertSame('MCP endpoint available', $status['content'][0]['text']);
		} finally {
			try {
				$user->delete();
			} finally {
				$theme->restore();
				$mcp->restore();
			}
		}
	}

	/**
	 * @param string $method protocol method
	 * @param array<string, mixed> $params operation params
	 * @param Credential $client authenticated MCP client
	 * @param bool $declare whether to send the MCP Apps capability
	 * @return array<string, mixed> MCP response as read over HTTP
	 */
	private function mcp(string $method, array $params, Credential $client, bool $declare = true): array {
		$version = McpProtocol::MODERN_VERSION;
		$params['_meta'] = [McpProtocol::META_VERSION => $version];
		if ($declare) {
			$params['_meta'][ChatAppsNegotiation::CLIENT_CAPABILITIES]['extensions'][ChatAppsNegotiation::EXTENSION] =
				['mimeTypes' => [ChatAppsNegotiation::MIME]];
		}
		$reply = Http::request('POST', Http::BASE . '/index.php/apps/mcp/', [
			'Authorization: ' . $client->authorization(), 'Content-Type: application/json',
			'Accept: application/json, text/event-stream', 'MCP-Protocol-Version: ' . $version,
			'Mcp-Method: ' . $method,
		], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], JSON_THROW_ON_ERROR));
		self::assertSame(200, $reply['status']);
		return json_decode($reply['body'], true, flags: JSON_THROW_ON_ERROR);
	}
}
