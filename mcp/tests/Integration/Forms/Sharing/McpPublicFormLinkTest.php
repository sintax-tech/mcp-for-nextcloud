<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Forms\Sharing;

use OCA\Forms\Db\SubmissionMapper;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Tests\Integration\Forms\Editing\EditAppSettings;
use OCA\Mcp\Tests\Integration\Forms\{FormsApiScene, FormsScene};
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\{Http, LoginFactory, McpClient, ServiceSwitchFixture};
use OCP\IConfig;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\LoggerInterface;

/** Exercise the native public page and anonymous OCS submit under normal Nextcloud application logging. */
#[Group('forms')]
final class McpPublicFormLinkTest extends IntegrationTestCase {
	private ?ServiceSwitchFixture $service = null;

	protected function setUp(): void {
		parent::setUp();
		if (getenv('MCP_IT_WITH_FORMS') !== '1' || getenv('MCP_IT_FORMS_VERSION') !== '5.5.2') {
			self::markTestSkipped('Requires pinned Forms 5.5.2.');
		}
		$this->service = ServiceSwitchFixture::open();
	}

	protected function tearDown(): void {
		try {
			$this->service?->restore();
		} finally {
			parent::tearDown();
		}
	}

	/** @return void Verifies the link lifecycle, native editor visibility and credential-free application logs. */
	public function testNativeLinkLifecycleAndApplicationLog(): void {
		$api = new FormsApiScene();
		$title = 'FM48f public fixture';
		$id = $api->form($title, ['maxSubmissions' => 3]);
		$grant = Server::get(GrantPolicy::class);
		$settings = new EditAppSettings();
		$mapper = Server::get(SubmissionMapper::class);
		$config = Server::get(IConfig::class);
		$logMarker = 'FM48f application log probe for form ' . $id;
		try {
			$grant->setGrant(FormsScene::OWNER, 'forms', 'link', true);
			$grant->setGrant(FormsScene::OWNER, 'forms', 'share', false);
			$grant->setGrant(FormsScene::EDITOR, 'forms', 'link', true);
			$api->share($id, 0, FormsScene::EDITOR, ['submit', 'edit']);
			$api->share($id, 0, FormsScene::READER, ['submit']);
			$question = $api->api(FormsScene::OWNER, 'POST', "forms/$id/questions", ['type' => 'short', 'text' => 'Public reply']);
			$owner = new McpClient(LoginFactory::bearer(FormsScene::OWNER));
			$editor = new McpClient(LoginFactory::bearer(FormsScene::EDITOR));
			$reader = new McpClient(LoginFactory::bearer(FormsScene::READER));
			$args = ['form_id' => $id];
			self::assertTrue($editor->tool('forms_create_link', $args)->isError());
			$settings->set('forms', 'allowPublicLink', false);
			self::assertTrue($owner->tool('forms_create_link', $args)->isError());
			$settings->set('forms', 'allowPublicLink', true);
			$level = $config->getSystemValueInt('loglevel', 2);
			self::assertSame(2, $level);
			Server::get(LoggerInterface::class)->warning($logMarker);

			$created = $this->confirm($owner, 'forms_create_link', $args);
			$relative = parse_url($created['url'], PHP_URL_PATH);
			$token = basename($relative);
			self::assertTrue(is_string($relative) && preg_match('/\A[A-Za-z0-9]{24}\z/', $token) === 1, 'Native link credential has the expected shape');
			foreach ([$owner, $editor] as $client) {
				$read = $client->tool('forms_read_form', $args);
				self::assertTrue($read->ok());
				$list = $client->tool('forms_list_forms');
				self::assertTrue($list->ok());
				$listed = array_column($list->json()['untrusted']['forms'], null, 'id');
				foreach ([$read->json()['untrusted']['form'], $listed[$id] ?? []] as $view) {
					$link = $view['links']['public'][0] ?? [];
					self::assertSame($created['shareId'], $link['shareId'] ?? null);
					self::assertTrue(hash_equals($created['url'], $link['url'] ?? ''), 'The editor view must return the native link');
					self::assertFalse($link['embedEnabled']);
					self::assertArrayNotHasKey('embedUrl', $link);
				}
			}
			$read = $reader->tool('forms_read_form', $args);
			self::assertTrue($read->ok());
			self::assertArrayNotHasKey('public', $read->json()['untrusted']['form']['links']);
			self::assertFalse(str_contains($read->text(), $token), 'The respondent read returned the credential');

			self::assertFalse($owner->tool('forms_list_shares', $args)->ok(), 'The link grant alone must not grant the shares list');
			$grant->setGrant(FormsScene::OWNER, 'forms', 'share', true);
			$shares = $owner->tool('forms_list_shares', $args);
			self::assertTrue($shares->ok());
			self::assertTrue($shares->json()['hasPublicLink']);
			self::assertFalse(str_contains($shares->text(), $token), 'The shares list returned the credential');
			$grant->setGrant(FormsScene::OWNER, 'forms', 'share', false);

			$page = $this->anonymous('GET', $relative);
			self::assertSame(200, $page['status']);
			self::assertTrue(str_contains($page['body'], $title), 'The anonymous page did not open the expected form');
			$submission = ['answers' => [$question['id'] => ['One synthetic anonymous answer']], 'shareHash' => $token];
			$reply = $this->anonymous('POST', "/ocs/v2.php/apps/forms/api/v3/forms/$id/submissions", $submission);
			self::assertContains($reply['status'], [200, 201]);
			self::assertSame(1, $mapper->countSubmissions($id));

			$revoked = $this->confirm($owner, 'forms_revoke_link', $args + ['share_id' => $created['shareId']], $token);
			self::assertSame($created['shareId'], $revoked['removedShareId']);
			$page = $this->anonymous('GET', $relative);
			self::assertFalse(str_contains($page['body'], $title), 'A revoked link still opened the form');
			$reply = $this->anonymous('POST', "/ocs/v2.php/apps/forms/api/v3/forms/$id/submissions", $submission);
			self::assertContains($reply['status'], [403, 404]);
			self::assertSame(1, $mapper->countSubmissions($id));

			$log = $config->getSystemValueString('logfile', $config->getSystemValueString('datadirectory') . '/nextcloud.log');
			$contents = is_file($log) ? file_get_contents($log) : '';
			self::assertTrue(is_string($contents) && str_contains($contents, $logMarker), 'The Nextcloud application log probe was not captured');
			self::assertFalse(str_contains($contents, $token), 'A public link credential appeared in the Nextcloud application log');
		} finally {
			$settings->restore();
			$grant->setGrant(FormsScene::OWNER, 'forms', 'share', false);
			$grant->setGrant(FormsScene::OWNER, 'forms', 'link', false);
			$grant->setGrant(FormsScene::EDITOR, 'forms', 'link', false);
			$api->api(FormsScene::OWNER, 'DELETE', "forms/$id");
		}
	}

	/**
	 * @param string $method Native anonymous HTTP method.
	 * @param string $path Observed native request path, potentially credential-bearing.
	 * @param array|null $body Native request body, potentially credential-bearing.
	 * @return array HTTP response for comparison without logging the request or response body.
	 */
	private function anonymous(string $method, string $path, ?array $body = null): array {
		try {
			return Http::request($method, Http::BASE . $path, ['OCS-APIRequest: true', 'Content-Type: application/json', 'Accept: application/json'],
				$body === null ? null : json_encode($body, JSON_THROW_ON_ERROR));
		} catch (\Throwable) {
			throw new \RuntimeException('Anonymous Forms request failed');
		}
	}

	/**
	 * @param McpClient $client Authenticated form owner.
	 * @param string $tool The exact public link tool under test.
	 * @param array $arguments Nonsecret tool arguments.
	 * @param string|null $token Existing link token for nondisclosure assertions only.
	 * @return array A verified native receipt.
	 */
	private function confirm(McpClient $client, string $tool, array $arguments, ?string $token = null): array {
		$preview = $client->tool($tool, $arguments);
		self::assertTrue($preview->ok(), 'Public link preview was refused');
		self::assertTrue($preview->structured()['requiresConfirmation']);
		if ($token !== null) {
			self::assertFalse(str_contains($preview->text(), $token), 'A revoke preview returned the credential');
		}
		$reply = $client->tool($tool, $arguments + ['confirm' => true, 'confirm_shared' => true,
			'plan_state' => $preview->structured()['plan_state']]);
		self::assertTrue($reply->ok(), 'Confirmed public link change was refused');
		$data = $reply->json();
		self::assertSame('applied', $data['status']);
		if ($token !== null) {
			self::assertFalse(str_contains($reply->text(), $token), 'A revoke receipt returned the credential');
		}
		return $data;
	}
}
