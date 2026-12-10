<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Exclusion;

use OCA\Mcp\Mcp\Apps\{ChatAppResources, ChatAppsNegotiation};
use OCA\Mcp\Mcp\Confirmation\PlanCard;
use OCA\Mcp\Mcp\Protocol\McpProtocol;
use OCA\Mcp\Tests\Integration\Support\Http;

/** Real Nextcloud files, grants and tag exclusions through the negotiated HTTP tool result. */
final class WriteCardTransportTest extends ExclusionTestCase {
	public function testPreviewReceiptAndExclusionUseTheSameAdmission(): void {
		$visible = $this->path('home', 'visible.txt');
		$hidden = $this->path('home', 'hidden.txt');
		$this->makeFile('home', 'visible.txt', "Team meeting at 10.\n");
		$this->tag($this->makeFile('home', 'hidden.txt', 'excluded text'));
		$this->exclude();

		$tools = array_column($this->rpc('tools/list')['tools'], null, 'name');
		$ui = $tools['files_edit']['_meta']['ui'];
		self::assertSame(ChatAppResources::PLAN_URI, $ui['resourceUri']);
		self::assertSame(['model'], $ui['visibility']);
		$resource = $this->rpc('resources/read', ['uri' => $ui['resourceUri']])['contents'][0];
		self::assertSame([], $resource['_meta']['ui']['csp']['connectDomains']);
		self::assertStringContainsString("connect-src 'none'", $resource['text']);

		$args = ['path' => $visible, 'content' => "Team meeting at 11.\n"];
		$params = ['name' => 'files_edit', 'arguments' => $args];
		$plain = $this->rpc('tools/call', $params, false);
		$displayed = $this->rpc('tools/call', $params);
		$card = $displayed['structuredContent'][PlanCard::KEY];
		unset($displayed['structuredContent'][PlanCard::KEY]);
		self::assertSame($plain, $displayed);
		self::assertSame('plan', $card['mode']);
		self::assertStringContainsString($visible, $plain['content'][0]['text']);
		self::assertStringContainsString($visible, json_encode($card, JSON_UNESCAPED_SLASHES));
		$diff = array_values(array_filter($card['rows'], static fn (array $row): bool => $row['kind'] === 'diff'))[0];
		self::assertStringContainsString('Team meeting at 10.', $diff['before']);
		self::assertStringContainsString('Team meeting at 11.', $diff['after']);
		self::assertSame("Team meeting at 10.\n", $this->node(self::ALICE, $visible)->getContent());

		$blocked = ['name' => 'files_edit', 'arguments' => ['path' => $hidden, 'content' => 'not written']];
		$refusal = $this->rpc('tools/call', $blocked);
		self::assertSame($this->rpc('tools/call', $blocked, false), $refusal);
		self::assertTrue($refusal['isError']);
		self::assertArrayNotHasKey('structuredContent', $refusal);
		self::assertStringNotContainsString('excluded text', $refusal['content'][0]['text']);

		$result = $this->rpc('tools/call', ['name' => 'files_edit', 'arguments' => $args + [
			'confirm' => true, 'etag' => $plain['structuredContent']['etag'],
		]]);
		$data = $result['structuredContent'];
		$receipt = $data[PlanCard::KEY];
		unset($data[PlanCard::KEY]);
		$text = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
		self::assertSame($text, $data);
		self::assertSame('receipt', $receipt['mode']);
		self::assertSame($visible, $text['path']);
		self::assertStringContainsString($visible, json_encode($receipt, JSON_UNESCAPED_SLASHES));
		self::assertSame("Team meeting at 11.\n", $this->node(self::ALICE, $visible)->getContent());
	}

	/**
	 * @param string $method MCP method
	 * @param array<string, mixed> $params JSON-RPC params
	 * @param bool $apps declare Apps support for this request
	 * @return array<string, mixed> decoded tool or resource result
	 */
	private function rpc(string $method, array $params = [], bool $apps = true): array {
		$meta = [McpProtocol::META_VERSION => McpProtocol::MODERN_VERSION];
		if ($apps) {
			$meta[ChatAppsNegotiation::CLIENT_CAPABILITIES] = [
				'extensions' => [ChatAppsNegotiation::EXTENSION => ['mimeTypes' => [ChatAppsNegotiation::MIME]]],
			];
		}
		$response = Http::request('POST', Http::BASE . '/index.php/apps/mcp/', [
			'Authorization: ' . $this->login(self::ALICE)->authorization(),
			'Content-Type: application/json',
			'Accept: application/json, text/event-stream',
			'MCP-Protocol-Version: ' . McpProtocol::MODERN_VERSION,
		], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params + ['_meta' => $meta]], JSON_THROW_ON_ERROR));
		self::assertSame(200, $response['status']);
		$body = json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
		self::assertArrayHasKey('result', $body, substr($response['body'], 0, 400));
		return $body['result'];
	}
}
