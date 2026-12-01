<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Protocol;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Protocol\ServerIdentity;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\Http;
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
use OCA\Mcp\Tests\Integration\Support\ServiceSwitchFixture;
use OCP\App\IAppManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;

/** Real HTTP initialize against NC34/35: serverInfo icons point to packaged SVGs served with 200 and image/svg+xml. */
final class ServerIconsTest extends IntegrationTestCase {
	private ?IUser $actor = null;
	private ?ServiceSwitchFixture $serviceSwitch = null;

	protected function setUp(): void {
		parent::setUp();
		$this->serviceSwitch = ServiceSwitchFixture::open();
		$uid = 'mcp-it-icons-' . bin2hex(random_bytes(4));
		$actor = Server::get(IUserManager::class)->createUser($uid, bin2hex(random_bytes(24)));
		self::assertInstanceOf(IUser::class, $actor);
		$this->actor = $actor;
		$policy = Server::get(GrantPolicy::class);
		$policy->setEligible($uid, true);
		$policy->setConnected($uid, true);
	}

	protected function tearDown(): void {
		$this->actor?->delete();
		$this->actor = null;
		$this->serviceSwitch?->restore();
		$this->serviceSwitch = null;
		parent::tearDown();
	}

	public function testInitializeAdvertisesReachableSvgIconsMatchingInstalledApp(): void {
		self::assertInstanceOf(IUser::class, $this->actor);
		$credential = LoginFactory::basic($this->actor->getUID());
		$payload = json_encode([
			'jsonrpc' => '2.0',
			'id' => 1,
			'method' => 'initialize',
			'params' => [
				'protocolVersion' => '2025-11-25',
				'capabilities' => (object)[],
				'clientInfo' => ['name' => 'integration-icons-test', 'version' => '1.0'],
			],
		], JSON_THROW_ON_ERROR);

		$response = Http::request('POST', Http::BASE . '/index.php/apps/mcp/', [
			'Authorization: ' . $credential->authorization(),
			'Content-Type: application/json',
			'Accept: application/json, text/event-stream',
		], $payload);

		self::assertSame(200, $response['status'], $response['body']);
		$body = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
		self::assertArrayHasKey('result', $body);
		$serverInfo = $body['result']['serverInfo'] ?? null;
		self::assertIsArray($serverInfo);
		self::assertSame(ServerIdentity::SERVER_NAME, $serverInfo['name'] ?? null);
		self::assertSame(Server::get(IAppManager::class)->getAppVersion('mcp'), $serverInfo['version'] ?? null);

		$icons = $serverInfo['icons'] ?? null;
		self::assertIsArray($icons);
		self::assertCount(2, $icons);
		self::assertSame('light', $icons[0]['theme'] ?? null);
		self::assertSame('dark', $icons[1]['theme'] ?? null);

		$expectedAssets = [
			'light' => ['file' => 'app-dark.svg', 'colour' => '#000'],
			'dark' => ['file' => 'app.svg', 'colour' => '#fff'],
		];

		foreach ($icons as $icon) {
			self::assertIsArray($icon);
			self::assertSame('image/svg+xml', $icon['mimeType'] ?? null);
			$src = $icon['src'] ?? null;
			self::assertIsString($src);
			self::assertStringStartsWith(Http::BASE . '/', $src);

			$expected = $expectedAssets[$icon['theme']];
			self::assertStringEndsWith('/img/' . $expected['file'], $src);

			$asset = Http::request('GET', $src);
			self::assertSame(200, $asset['status'], $src);
			self::assertSame(1, preg_match('/^content-type:\s*image\/svg\+xml(?:\s*;[^\r\n]*)?\r?$/mi', $asset['headers']), $asset['headers']);
			self::assertStringContainsString('<svg', $asset['body']);
			self::assertStringContainsString($expected['colour'], $asset['body']);
		}
	}
}
