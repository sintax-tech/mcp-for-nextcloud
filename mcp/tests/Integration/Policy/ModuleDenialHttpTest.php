<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Policy;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Review\ReviewNoticeStore;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Settings\ReadActivationNotices;
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\Http;
use OCA\Mcp\Tests\Integration\Support\LoginFactory;
use OCP\App\IAppManager;
use OCP\IGroupManager;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\Server;

/** The admin's saved denial survives actual app activation and grants added by a group later. */
final class ModuleDenialHttpTest extends IntegrationTestCase {
	/** A disabled native app and a user without eligibility can be denied through the ordinary admin command. */
	public function testModuleDenialSurvivesAppAndGroupActivation(): void {
		$apps = Server::get(IAppManager::class);
		$this->assertTrue($apps->isEnabledForAnyone('notes'), 'Notes is part of the integration cell');
		$restriction = $apps->getAppRestriction('notes');
		$id = 'mcp-it-denial-' . bin2hex(random_bytes(5));
		$users = Server::get(IUserManager::class);
		$user = $users->createUser($id, bin2hex(random_bytes(16)));
		$defaultUser = $users->createUser($id . '-default', bin2hex(random_bytes(16)));
		$appConfig = Server::get(IAppConfig::class);
		$noticeKeys = ['read_activation_notes', ReviewNoticeStore::PREFIX . ReadActivationNotices::NOTICE];
		$savedNotices = [];
		foreach ($noticeKeys as $noticeKey) {
			$savedNotices[$noticeKey] = $appConfig->getValueString('mcp', $noticeKey, lazy: true);
			$appConfig->deleteKey('mcp', $noticeKey);
		}
		$config = Server::get(IConfig::class);
		$service = $config->getAppValue('mcp', 'service_enabled', '');
		$group = null;
		try {
			$policy = Server::get(GrantPolicy::class);
			$defaultId = $defaultUser->getUID();
			$config->setAppValue('mcp', 'service_enabled', '1');
			$this->assertFalse($policy->eligible($id));
			$apps->disableApp('notes');
			$page = $this->request('GET', 'grants?search=' . rawurlencode($id));
			$this->assertArrayNotHasKey('notes', $page['catalog']);
			$this->assertArrayHasKey('notes', $page['unavailableCatalog']);
			$read = $this->inspectNotesRead($id);
			$this->assertFalse($read['allowed']);
			$this->assertSame(['eligibility', 'connection', 'app'], $read['activationRequired']);
			$command = ['uid' => $id, 'module' => 'notes', 'operation' => '*', 'state' => 'deny'];
			$saved = $this->request('POST', 'grants/commands', ['expectedRevision' => $page['revision'], 'commands' => [$command]]);
			$this->assertSame(1, $saved['changed']);
			$this->assertSame([], $this->inspectNotesRead($id)['activationRequired']);

			$policy->setEligible($id, true);
			$policy->setConnected($id, true);
			$policy->setEligible($defaultId, true);
			$policy->setConnected($defaultId, true);
			$apps->enableApp('notes');
			$this->assertTrue($apps->isEnabledForUser('notes', $user));
			$this->assertActivationNotice($defaultId, $id);
			$group = Server::get(IGroupManager::class)->createGroup($id);
			$this->assertNotNull($group);
			$group->addUser($user);
			$state = $this->request('GET', 'group-grants?gid=' . rawurlencode($id));
			$body = ['gid' => $id, 'expectedRevision' => $state['revision'], 'grants' => ['_system' => ['eligible'], 'notes' => ['edit']]];
			$preview = $this->request('POST', 'group-grants/preview', $body);
			$this->request('PUT', 'group-grants', $body + ['previewId' => $preview['previewId']]);
			$this->assertTrue($policy->eligible($id));
			$this->assertFalse($policy->granted($id, 'notes', 'read'));
			$this->assertFalse($policy->granted($id, 'notes', 'edit'));
			$this->assertSame('module_deny', $this->inspectNotesRead($id)['grant']['source']);
			$names = array_column(Server::get(ToolRegistry::class)->definitions($id), 'name');
			$this->assertContains('files_list', $names);
			$this->assertNotContains('notes_list', $names);

			$page = $this->request('GET', 'grants?search=' . rawurlencode($id));
			$command['state'] = 'inherit';
			$this->request('POST', 'grants/commands', ['expectedRevision' => $page['revision'], 'commands' => [$command]]);
			$this->assertTrue($policy->granted($id, 'notes', 'read'));
			$this->assertTrue($policy->granted($id, 'notes', 'edit'));
		} finally {
			try {
				try {
					$group?->delete();
					$user->delete();
					$defaultUser->delete();
				} finally {
					$restriction === [] ? $apps->enableApp('notes') : $apps->enableAppForGroups('notes', $restriction);
				}
			} finally {
				foreach ($savedNotices as $noticeKey => $oldNotice) {
					$oldNotice === '' ? $appConfig->deleteKey('mcp', $noticeKey) : $appConfig->setValueString('mcp', $noticeKey, $oldNotice, lazy: true);
				}
				$service === '' ? $appConfig->deleteKey('mcp', 'service_enabled') : $config->setAppValue('mcp', 'service_enabled', $service);
			}
		}
	}

	/** @return array<string,mixed> the administrative verdict for Notes read */
	private function inspectNotesRead(string $uid): array {
		$operations = $this->request('GET', 'inspector/access?uid=' . rawurlencode($uid))['operations'];
		foreach ($operations as $row) {
			if ($row['module'] === 'notes' && $row['operation'] === 'read') {
				return $row;
			}
		}
		self::fail('The inspector did not include notes.read');
	}

	/** The event names only the default reader. Dismissal persists without changing the policy or audience. */
	private function assertActivationNotice(string $defaultId, string $deniedId): void {
		$appConfig = Server::get(IAppConfig::class);
		$notices = Server::get(ReviewNoticeStore::class);
		$notice = $notices->get(ReadActivationNotices::NOTICE);
		$this->assertNotNull($notice);
		$uids = array_column($notice['items'], 'uid');
		$this->assertContains($defaultId, $uids);
		$this->assertNotContains($deniedId, $uids);
		Server::get(ReadActivationNotices::class)->observe('notes', enabled: true);
		$this->assertSame($notice, $notices->get(ReadActivationNotices::NOTICE));
		$this->assertSame(['dismissed' => true], $this->request('POST', 'review-notices/read_activation/dismiss', []));
		$appConfig->clearCache();
		Server::get(ReadActivationNotices::class)->observe('notes');
		$this->assertNull($notices->get(ReadActivationNotices::NOTICE));
		$this->assertTrue(Server::get(GrantPolicy::class)->granted($defaultId, 'notes', 'read'));
	}

	/** @return array<string,mixed> JSON from the real admin route, through Apache */
	private function request(string $method, string $path, ?array $body = null): array {
		$headers = ['Authorization: ' . LoginFactory::basic('admin')->authorization(),
			'OCS-APIRequest: true', 'Content-Type: application/json', 'Accept: application/json'];
		$response = Http::request($method, Http::BASE . '/index.php/apps/mcp/api/' . $path, $headers,
			$body === null ? null : json_encode($body, JSON_THROW_ON_ERROR));
		$this->assertSame(200, $response['status'], $method . ' ' . $path . ': ' . $response['body']);
		return json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
	}
}
