<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Files;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Files\Importing\AttachmentImportSettings;
use OCA\Mcp\Tests\Integration\Fixtures;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\Credential;
use OCA\Mcp\Tests\Integration\Support\Http;
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
use OCA\Mcp\Tests\Integration\Support\NativeAppConfigSnapshot;
use OCA\Mcp\Tests\Integration\Support\PolicyCellSnapshot;
use OCA\Mcp\Tests\Integration\Support\ScenePolicySetup;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\Server;

/** The native Nextcloud container wires the current HTTP request into attachment discovery and admission. */
final class AttachmentClientHttpTest extends IntegrationTestCase {
	private const ATTACHMENT_TOOLS = ['files_import_attachment', 'files_replace_with_attachment'];

	/** @return void Requests using one credential see only the capabilities of their current client. */
	public function testAttachmentToolsFollowTheCurrentRequest(): void {
		$uid = Fixtures::ALICE;
		$grants = [['files', 'create'], ['files', 'edit'], ['files', 'import_url']];
		$cells = PolicyCellSnapshot::capture([$uid], $grants);
		$config = new NativeAppConfigSnapshot(Server::get(IAppConfig::class), Server::get(IConfig::class), 'mcp');
		try {
			$policy = Server::get(GrantPolicy::class);
			$policy->setGlobalEnabled(true);
			ScenePolicySetup::actors($policy, [$uid]);
			foreach ($grants as [$module, $operation]) {
				$policy->setGrant($uid, $module, $operation, true);
			}
			Server::get(AttachmentImportSettings::class)->save(true, ['files.oaiusercontent.com'], 20);
			$credential = LoginFactory::basic($uid);
			$openAi = 'openai-mcp/2.3';
			$opened = self::rpc($credential, $openAi, 'initialize', [
				'protocolVersion' => '2025-06-18', 'clientInfo' => ['name' => 'ChatGPT', 'version' => '2.3'],
			]);
			self::assertSame('2025-06-18', $opened['result']['protocolVersion']);
			$tools = array_column(self::rpc($credential, $openAi, 'tools/list')['result']['tools'], null, 'name');
			foreach (self::ATTACHMENT_TOOLS as $name) {
				self::assertSame(['file'], $tools[$name]['_meta']['openai/fileParams']);
			}
			foreach (['Claude-User', 'openai-mcpx/1', ''] as $agent) {
				$visible = array_column(self::rpc($credential, $agent, 'tools/list')['result']['tools'], 'name');
				self::assertContains('files_list', $visible);
				foreach (self::ATTACHMENT_TOOLS as $name) {
					self::assertNotContains($name, $visible);
					$call = self::rpc($credential, $agent, 'tools/call', ['name' => $name, 'arguments' => [
						'file' => ['download_url' => 'https://files.oaiusercontent.com/fixture', 'file_id' => 'fixture'],
						'path' => '/fixture.pdf', 'confirm' => true,
					]]);
					self::assertSame('Unknown tool', $call['error']['message']);
				}
				$guide = self::rpc($credential, $agent, 'tools/call', ['name' => 'mcp_guide', 'arguments' => ['module' => 'files']]);
				self::assertStringNotContainsString('files.import_url', json_encode($guide['result'], JSON_THROW_ON_ERROR));
			}
			self::assertContains(self::ATTACHMENT_TOOLS[0], array_column(self::rpc($credential, $openAi, 'tools/list')['result']['tools'], 'name'));
		} finally {
			$cells->restore();
			$config->restore();
		}
	}

	/**
	 * @param Credential $credential The same authenticated account across requests
	 * @param string $agent User-Agent, omitted when empty
	 * @param string $method JSON-RPC method
	 * @param array<string,mixed> $params Request parameters
	 * @return array<string,mixed> Decoded JSON-RPC response
	 */
	private static function rpc(Credential $credential, string $agent, string $method, array $params = []): array {
		$headers = ['Authorization: ' . $credential->authorization(), 'Content-Type: application/json',
			'Accept: application/json, text/event-stream', 'MCP-Protocol-Version: 2025-06-18'];
		if ($agent !== '') {
			$headers[] = 'User-Agent: ' . $agent;
		}
		$response = Http::request('POST', Http::BASE . '/index.php/apps/mcp/', $headers,
			json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object)$params], JSON_THROW_ON_ERROR));
		self::assertSame(200, $response['status'], $method);
		return json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
	}
}
