<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Access\ResourceScope\ScopeReader;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Modules\Mail\Integration\{MailGateway, MailMessageGateway, ScopedMailGateway, ScopedMailMessageGateway};
use OCA\Mcp\Modules\Mail\Locating\MailResourceScope;
use OCA\Mcp\Modules\Mail\MailLinks;
use OCA\Mcp\Platform\Time\UserTimezone;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use OCA\Mcp\Tests\Unit\Tools\Mail\{FakeMailLinks, FakeMailMessageApp};
use OCP\App\IAppManager;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

/** Two own accounts and a foreign account behind the same scoped boundaries used by published work. */
final class MailScopeWorld {
	/** Native application with a journal of all server commands and effects. */
	public FakeMailMessageApp $app;
	/** Decorated account boundary. */
	public ScopedMailGateway $accounts;
	/** Decorated message boundary. */
	public ScopedMailMessageGateway $messages;
	/** @var list<string>|null current operation's allow-list; null means unrestricted */
	public ?array $allowed = ['account:11'];
	/** Whether the current operation can read policy. */
	public bool $available = true;
	/** Registry grants, independent of the resource allow-list. */
	public GrantPolicy $grants;
	/** Stable confirmation state signer. */
	public PlanState $states;
	/** Native app version for plan compatibility. */
	public IAppManager $apps;
	/** Actor timezone for message projections. */
	public UserTimezone $timezones;
	/** Deterministic app links. */
	public MailLinks $links;

	/** @param TestCase $test test double factory; changing the allow-list simulates the next operation's snapshot */
	public function __construct(TestCase $test) {
		$stub = \Closure::bind(static fn (string $type): object => TestCase::createStub($type), null, TestCase::class);
		$this->app = (new FakeMailMessageApp())->withAccount(11, 'alice', 'Selected', 'alice@example.com')
			->withAccount(22, 'alice', 'Hidden', 'hidden@example.com')->withAccount(33, 'bob', 'Foreign', 'bob@example.com');
		foreach ([11 => [1, 4, 5], 22 => [2, 6, 7], 33 => [3, 8, 9]] as $account => [$inbox, $sent, $drafts]) {
			$this->app->accountSettings[$account] = ['sent' => $sent, 'drafts' => $drafts];
			$this->app->withFolder($account, ['id' => $inbox, 'name' => 'INBOX-' . $account])
				->withFolder($account, ['id' => $sent, 'name' => 'Sent-' . $account])
				->withFolder($account, ['id' => $drafts, 'name' => 'Drafts-' . $account]);
		}
		foreach ([1 => 50, 2 => 60, 3 => 90] as $box => $id) {
			$this->app->withMessage($box, ['id' => $id, 'subject' => 'Subject ' . $id, 'threadRootId' => '<shared@example.com>']);
		}
		$reader = $stub(ScopeReader::class);
		$reader->method('assertReadable')->willReturnCallback(function (): void {
			if (!$this->available) { throw new PolicyUnavailable(); }
		});
		$reader->method('inScope')->willReturnCallback(fn (string $uid, string $module, string $id): bool => $this->allowed === null || in_array($id, $this->allowed, true));
		$scope = new MailResourceScope($reader);
		$accounts = new MailGateway($this->app);
		$this->accounts = new ScopedMailGateway($accounts, $scope);
		$this->messages = new ScopedMailMessageGateway(new MailMessageGateway($this->app), $accounts, $scope);
		$this->grants = InMemoryConfig::policy((new InMemoryConfig())->mock($test), new InMemoryOAuthStore());
		$this->grants->setGrant('alice', 'mail', 'messages', true);
		$config = $stub(IConfig::class);
		$config->method('getSystemValueString')->willReturn('instance-secret');
		$config->method('getUserValue')->willReturn('UTC');
		$this->states = new PlanState($config);
		$this->timezones = new UserTimezone($config);
		$this->apps = $stub(IAppManager::class);
		$this->apps->method('getAppVersion')->willReturn('5.12.5');
		$this->apps->method('isEnabledForUser')->willReturn(true);
		$this->links = FakeMailLinks::create($test);
	}
}
