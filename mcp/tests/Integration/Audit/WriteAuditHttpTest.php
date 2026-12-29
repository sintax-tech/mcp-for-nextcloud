<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Integration\Audit;

use OC\Installer;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Activity\WriteActivitySetting;
use OCA\Mcp\Mcp\Audit\{AuditLogState, WriteAuditSetting};
use OCA\Mcp\Mcp\Confirmation\{ConfirmationPolicies, ConfirmationPolicy};
use OCA\Mcp\Tests\Integration\IntegrationTestCase;
use OCA\Mcp\Tests\Integration\Support\{AdminWebSession, Http, LoginFactory, McpClient, NativeAppConfigSnapshot, ToolReply};
use OCP\App\IAppManager;
use OCP\Files\IRootFolder;
use OCP\{IAppConfig, IConfig, IUser, IUserManager, Server};

/** MCP writes in the real Auditing app. Everything the administrator needs is done over the pages of Nextcloud. */
final class WriteAuditHttpTest extends IntegrationTestCase {
	use AdminWebSession;

	/** Text present in everything the test writes, and forbidden in every entry. */
	private const PRIVATE = 'Segredo';

	/** The two kinds of entry this app sends. */
	private const WRITE = 'MCP write finished for ';
	private const WAIVER = 'MCP confirmation waived for ';

	/** @var list<IUser> disposable accounts */
	private array $actors = [];
	private ?NativeAppConfigSnapshot $settings = null;
	private bool $audited = false;
	private int $level = 2;
	private mixed $condition = null;
	private int $start = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->settings = new NativeAppConfigSnapshot(Server::get(IAppConfig::class), Server::get(IConfig::class), 'mcp');
		$this->audited = Server::get(IAppManager::class)->isEnabledForAnyone(AuditLogState::APP);
		$this->level = Server::get(IConfig::class)->getSystemValueInt('loglevel', 2);
		$this->condition = Server::get(IConfig::class)->getSystemValue('log.condition', null);
		$this->start = is_file($this->log()) ? (int)filesize($this->log()) : 0;
		Server::get(IAppConfig::class)->deleteKey('mcp', WriteAuditSetting::CONFIG_KEY);
		Server::get(IAppConfig::class)->deleteKey('mcp', WriteActivitySetting::CONFIG_KEY);
	}

	protected function tearDown(): void {
		try {
			$this->rules($this->condition);
			$this->logLevel($this->level);
			$apps = Server::get(IAppManager::class);
			$this->audited ? $apps->enableApp(AuditLogState::APP) : $apps->disableApp(AuditLogState::APP);
		} finally {
			foreach ($this->actors as $actor) {
				$actor->delete();
			}
			Server::get(IAppConfig::class)->clearCache();
			$this->settings?->restore();
			parent::tearDown();
		}
	}

	/** From a new installation to a kept entry: each condition that is missing is named by the panel. */
	public function testEachWriteOfEveryAccountIsOneEntryOnceTheAdministratorFollowsThePanel(): void {
		[$alice, $alices] = $this->actor();
		[$bob, $bobs] = $this->actor();

		Server::get(IAppManager::class)->disableApp(AuditLogState::APP);
		$this->turn(true);
		self::assertStringContainsString('/settings/apps/disabled/admin_audit"', $this->warning('settings/apps'));
		$this->write($alices, 'disabled');
		self::assertSame([], $this->entries(), 'a write works with the app disabled');

		$this->enableAuditing();
		$this->logLevel(2);
		self::assertStringContainsString('/settings/admin/logging"', $this->warning('settings/admin/logging'));
		$this->write($alices, 'discarded');
		self::assertSame([], $this->entries(), 'the default level of the server discards the entries of the app');

		$this->logLevel(1);
		self::assertNull($this->warning(null));
		$first = $this->write($alices, 'first')->json()['fileId'];
		$second = $this->write($bobs, 'second')->json()['fileId'];
		$expected = [
			self::WRITE . $alice . ': tool=files_create module=files result=written item_type=file item_id=' . $first,
			self::WRITE . $bob . ': tool=files_create module=files result=written item_type=file item_id=' . $second,
		];
		self::assertSame($expected, $this->entries());

		// A read, a plan, a refusal and an invalid call.
		self::assertTrue($alices->tool('files_read', ['path' => '/' . self::PRIVATE . ' first.md'])->ok());
		self::assertTrue($alices->tool('files_create', ['path' => '/' . self::PRIVATE . ' plan.md', 'content' => 'x'])->structured()['requiresConfirmation']);
		self::assertFalse($alices->tool('files_edit', ['path' => '/' . self::PRIVATE . ' missing.md', 'content' => 'x', 'confirm' => true])->ok());
		self::assertFalse($alices->tool('files_create', ['confirm' => true])->ok());
		self::assertSame($expected, $this->entries());

		$this->turn(false);
		$this->write($alices, 'off');
		self::assertSame($expected, $this->entries(), 'off again');
		self::assertStringNotContainsStringIgnoringCase(self::PRIVATE, implode("\n", $this->entries()));
	}

	/** With a custom rule the server decides line by line, so the panel only asks to check, whether or not a line is kept. */
	public function testTheWarningOfACustomRulePromisesNeitherResult(): void {
		[$alice, $client] = $this->actor();
		$this->enableAuditing();
		$this->turn(true);
		$kept = [];
		$ids = [];
		// The plain level says the opposite of what each rule does.
		foreach ([[2, 1, 'kept'], [1, 2, 'dropped']] as [$plain, $rule, $name]) {
			$this->rules(null);
			$this->logLevel($plain);
			$this->rules(['matches' => [['apps' => [AuditLogState::APP], 'message' => self::WRITE, 'loglevel' => $rule]]]);
			$rules = 'depends on the rules that apply to each entry';
			$warning = (string)$this->warning('settings/admin/logging', $rules);
			self::assertStringContainsString($rules, $warning);
			self::assertStringNotContainsStringIgnoringCase('nothing is recorded', $warning);
			$ids[$name] = $this->write($client, $name)->json()['fileId'];
			$kept[$name] = count($this->entries());
		}
		self::assertSame(['kept' => 1, 'dropped' => 1], $kept);
		self::assertSame([self::WRITE . $alice . ': tool=files_create module=files result=written item_type=file item_id=' . $ids['kept']], $this->entries());
	}

	/** The entry of a waived confirmation needs the same app and level, but not the switch, and never reads like a write. */
	public function testAWaiverKeepsItsOwnEntryWithTheSwitchOff(): void {
		[$alice, $client] = $this->actor();
		Server::get(IRootFolder::class)->getUserFolder($alice)->newFolder('audit');
		$policies = Server::get(ConfirmationPolicies::class);
		$policy = $policies->add(ConfirmationPolicy::fromArray(['operation' => 'files_mkdir', 'users' => [$alice], 'folder' => '/audit']));
		try {
			$this->enableAuditing();
			$this->logLevel(2);
			$this->warning('settings/admin/logging');
			$this->waived($client, 'discarded');
			self::assertSame([], $this->entries());

			$this->logLevel(1);
			$this->warning(null);
			$this->waived($client, 'kept');
			$waiver = self::WAIVER . $alice . ': operation=files_mkdir target=/audit/kept policy=' . $policy;
			self::assertSame([$waiver], $this->entries());

			$this->turn(true);
			$this->waived($client, 'both');
			self::assertSame([$waiver, self::WAIVER . $alice . ': operation=files_mkdir target=/audit/both policy=' . $policy,
				self::WRITE . $alice . ': tool=files_mkdir module=files result=written'], $this->entries());
		} finally {
			$policies->revoke($policy);
		}
	}

	/** @return array{string, McpClient} account that may read and create files, and its client */
	private function actor(): array {
		$uid = 'mcp-it-gen-' . bin2hex(random_bytes(6));
		$user = Server::get(IUserManager::class)->createUser($uid, bin2hex(random_bytes(24)));
		self::assertInstanceOf(IUser::class, $user);
		$this->actors[] = $user;
		$policy = Server::get(GrantPolicy::class);
		$policy->setGlobalEnabled(true);
		$policy->setEligible($uid, true);
		$policy->setConnected($uid, true);
		foreach (['read', 'create', 'edit'] as $operation) {
			$policy->setGrant($uid, 'files', $operation, true);
		}
		return [$uid, new McpClient(LoginFactory::basic($uid))];
	}

	/** Plans, then confirms, as a client does. */
	private function write(McpClient $client, string $name): ToolReply {
		$arguments = ['path' => '/' . self::PRIVATE . ' ' . $name . '.md', 'content' => self::PRIVATE];
		$plan = $client->tool('files_create', $arguments);
		self::assertTrue($plan->structured()['requiresConfirmation'] ?? false, $plan->describe());
		$state = isset($plan->structured()['plan_state']) ? ['plan_state' => $plan->structured()['plan_state']] : [];
		$reply = $client->tool('files_create', $arguments + ['confirm' => true] + $state);
		self::assertTrue($reply->ok(), $reply->describe());
		self::assertArrayNotHasKey('requiresConfirmation', $reply->structured());
		return $reply;
	}

	/** Creates a folder that a policy lets through without asking. */
	private function waived(McpClient $client, string $name): void {
		$reply = $client->tool('files_mkdir', ['path' => '/audit/' . $name]);
		self::assertTrue($reply->ok(), $reply->describe());
		self::assertArrayHasKey('confirmationWaivedBy', $reply->json(), $reply->describe());
	}

	/** Uses the switch of the admin page, over its own route. */
	private function turn(bool $enabled): void {
		self::assertSame(['enabled' => $enabled], json_decode($this->put('/apps/mcp/api/write-audit', ['enabled' => $enabled]), true));
	}

	/** Enables the bundled app as the Apps page does: a new server has never installed it. */
	private function enableAuditing(): void {
		Server::get(Installer::class)->installApp(AuditLogState::APP);
		Server::get(IAppManager::class)->enableApp(AuditLogState::APP);
	}

	/** Uses the native Logging page, so nothing here needs a terminal. */
	private function logLevel(int $level): void {
		$this->put('/apps/logreader/api/settings', ['settingsKey' => 'logLevel', 'settingsValue' => $level]);
	}

	/** @param mixed $condition custom log rules; they have no page, so an administrator edits the configuration file */
	private function rules(mixed $condition): void {
		$config = Server::get(IConfig::class);
		$condition === null ? $config->deleteSystemValue('log.condition') : $config->setSystemValue('log.condition', $condition);
	}

	/**
	 * @param array<string, mixed> $body JSON body
	 * @return string answer of a route of the administrator
	 */
	private function put(string $route, array $body): string {
		$reply = Http::request('PUT', Http::BASE . '/index.php' . $route,
			[...$this->adminSession(), 'Content-Type: application/json', 'Accept: application/json'], json_encode($body));
		self::assertSame(200, $reply['status'], $reply['body']);
		return $reply['body'];
	}

	/**
	 * What the panel says is missing. The web server may keep its app configuration for a few seconds.
	 *
	 * @param string|null $link part of the expected link, which must open; null when nothing is missing
	 * @param string $text text the warning must have
	 * @return string|null the warning with its link
	 */
	private function warning(?string $link, string $text = ''): ?string {
		$headers = [...$this->adminSession(), 'Accept: text/html'];
		$found = false;
		for ($i = 0; $i < 60; $i++) {
			$page = Http::request('GET', Http::BASE . '/index.php/settings/admin/mcp', $headers);
			self::assertSame(200, $page['status']);
			self::assertStringContainsString('id="mcp-write-audit"', $page['body']);
			$found = preg_match('~id="mcp-write-audit-missing">.*?<a href="([^"]+)"~s', $page['body'], $match) === 1;
			if ($link === null ? !$found : $found && str_contains($match[1], $link) && str_contains($match[0], $text)) {
				break;
			}
			usleep(250000);
		}
		if ($link === null) {
			self::assertFalse($found, 'the panel still warns');
			return null;
		}
		self::assertTrue($found && str_contains($match[1], $link), 'the panel does not warn about ' . $link);
		$path = (string)parse_url(html_entity_decode($match[1], ENT_QUOTES), PHP_URL_PATH);
		self::assertSame(200, Http::request('GET', Http::BASE . $path, $headers)['status'], $path);
		return $match[0];
	}

	/** @return string file of the Auditing app, at its default place */
	private function log(): string {
		return Server::get(IConfig::class)->getSystemValueString('datadirectory') . '/audit.log';
	}

	/** @return list<string> entries of MCP since the test began, whoever they are about */
	private function entries(): array {
		clearstatcache();
		$added = is_file($this->log()) ? (string)file_get_contents($this->log(), offset: $this->start) : '';
		$messages = array_map(static fn (string $line): string => json_decode($line, true, flags: JSON_THROW_ON_ERROR)['message'],
			array_values(array_filter(explode("\n", $added))));
		return array_values(array_filter($messages, static fn (string $message): bool => str_starts_with($message, 'MCP ')));
	}
}
