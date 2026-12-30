<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Files;

use OCA\Mcp\Modules\Files\Checkout\CheckoutTokenStore;
use OCA\Mcp\OAuth\Storage\TokenHasher;
use OCA\Mcp\Tests\Unit\Checkout\InMemoryCheckoutTokenStore;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\Platform\FileAccess\FakeLockManager;
use OCA\Mcp\Tests\Unit\Tools\FakeTree;
use OCA\Mcp\Tests\Unit\Tools\FakeUsers;
use OCA\Mcp\Mcp\Guide\ToolGuideNote;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidator;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Platform\FileAccess\SharedWriteGuard;
use OCA\Mcp\Modules\Files\Checkout\CheckoutService;
use OCA\Mcp\Modules\Files\Writing\ContentCommit;
use OCA\Mcp\Modules\Files\Writing\ContentWritePlan;
use OCA\Mcp\Modules\Files\Backups\FileBackup;
use OCA\Mcp\Modules\Files\Creation\FileCreation;
use OCA\Mcp\Modules\Files\Editing\EditFileHandler;
use OCA\Mcp\Modules\Files\Editing\ReplaceFileHandler;
use OCA\Mcp\Modules\Files\Editing\RestoreVersionHandler;
use OCA\Mcp\Modules\Files\Images\ImageTools;
use OCA\Mcp\Modules\Files\Reorganization\MovePlanner;
use OCA\Mcp\Modules\Files\Integration\MoveReport;
use OCA\Mcp\Modules\Files\Reorganization\Reorganization;
use OCA\Mcp\Modules\Files\FilesModule;
use OCA\Mcp\Modules\Files\Images\OcrSupport;
use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\Extraction\TextExtractor;
use OCA\Mcp\Modules\Files\Integration\VersionRestore;
use OCA\Mcp\Modules\Files\Integration\VersionTools;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Confirmation\WriteGate;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\ITempManager;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IPreview;
use OCP\IUserManager;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;
use PHPUnit\Framework\TestCase;

/**
 * Wiring shared by the Files tool tests: a personal tree under /alice/files, files_versions enabled and
 * a real time, plus the tools built exactly the way the registry builds them.
 */
abstract class FilesToolsTestCase extends TestCase {
	/** Tools whose confirmed call gives back the plan_state of its plan. */
	protected const STATEFUL_PLANS = ['files_share', 'files_unshare'];
	/** Tools whose plan carries a plan_state only for a folder checked while exclusions are active. */
	protected const FOLDER_MOVES = ['files_move', 'files_move_batch', 'files_undo_batch'];
	/** The plan_state of a confirmed call whose plan refused: no state the write could ever compute. */
	protected const UNPLANNED_STATE = 'no-plan-was-shown';
	protected FakeTree $tree;
	protected InMemoryCheckoutTokenStore $store;
	protected IAppManager $apps;
	/** Whether the Workflow OCR app counts as enabled. */
	protected bool $ocrActive = false;
	protected IUserManager $users;
	protected IUser $user;
	protected ITimeFactory $time;
	protected InMemoryBatchStore $batches;
	/** The store the module records batches in, when a test needs the production one instead of {@see self::$batches}. */
	protected ?\OCA\Mcp\Modules\Files\Reorganization\BatchStore $batchStore = null;
	protected ITempManager $temp;
	protected \OCA\Mcp\Tests\Unit\InMemoryConfig $config;
	protected IPreview $previewManager;
	protected ISystemTagManager $tagManager;
	protected ISystemTagObjectMapper $tagMapper;
	protected \Psr\Log\LoggerInterface $logger;
	protected FilesModule $module;
	/** files_lock behind ILockManager, without any lock until a test puts one. */
	protected FakeLockManager $locks;
	protected ?\OCA\Mcp\Access\Visibility\VisibilityGuard $visibilityGuard = null;
	/** Tag assignments a folder move asks by file id; none unless a test sets them before the common setup. */
	protected ?ISystemTagObjectMapper $nativeTags = null;
	/** @var list<string> tokens handed out per route, in order */
	protected array $issued = [];
	/** @var array<string, string> accounts the sharing tools know, uid => display name */
	protected array $people = ['alice' => 'Alice', 'bruno' => 'Bruno Lima', 'carla' => 'Carla Dias'];
	/** @var array<string, array{name:string, members:list<string>}> groups the sharing tools know, by gid */
	protected array $groups = ['finance' => ['name' => 'Financeiro', 'members' => ['alice', 'bruno']], 'board' => ['name' => 'Diretoria', 'members' => ['carla']]];
	/** Grants of the sharing tools: read only until a test allows share or link. */
	protected \OCA\Mcp\Access\Grants\GrantPolicy $sharePolicy;
	/** @var list<string> passwords the password_policy generator hands out for links, in order; empty means no generator */
	protected array $linkPasswords = [];
	/** Whether the password policy refuses every password, as one no generated password can meet. */
	protected bool $refuseAllPasswords = false;
	/** @var (\Closure(string): \Throwable)|null what a broken policy listener throws for the candidate it validates, null for none */
	protected ?\Closure $passwordPolicyFailure = null;
	/** Logger of the share writer, to check that only the exception class is logged. */
	protected \Psr\Log\LoggerInterface $shareLogger;
	/** Shares alice created, behind the IShareManager double of files_list_shares. */
	protected \OCA\Mcp\Tests\Unit\Tools\Files\Sharing\FakeShares $shares;
	/** Logger of files_upload and files_create, to check that a failed write logs the exception class only. */
	protected \Psr\Log\LoggerInterface $creationLogger;
	/** Nextcloud's file name rules, as a default install applies them. */
	protected FakeFilenameValidator $filenames;
	/** @var list<string> apps enabled for alice; a test can empty it to simulate files_versions being off */
	protected array $enabled = ['files_versions'];

	/** Root lookup follows the current tree when a scenario rebuilds its fixtures. */
	protected function visibilityRoot(): \OCP\Files\IRootFolder {
		$root = $this->createMock(\OCP\Files\IRootFolder::class);
		$root->method('getUserFolder')->willReturnCallback(fn () => $this->tree->rootFolder());
		return $root;
	}

	/** @return string Guide notes with all Files tools visible */
	protected function filesGuideNotes(): string {
		return implode("\n", ToolGuideNote::visible($this->module->guideNotes(), $this->module->definitions()));
	}

	protected function setUp(): void {
		$this->tree = new FakeTree($this);
		$this->tree->mounts->tagMapper = $this->nativeTags;
		$this->tree->addFolder('/alice/files/Documentos');
		$this->tree->addFile('/alice/files/Documentos/ata.md', "# Ata\nolá", 'text/markdown');
		$this->store = new InMemoryCheckoutTokenStore();

		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->willReturnCallback(fn (string $uid) => $uid === 'alice'
			? $this->tree->rootFolder()
			: throw new \LogicException('other user'));
		$this->temp = $this->createMock(ITempManager::class);
		$this->temp->method('getTemporaryFile')->willReturnCallback(fn () => tempnam(sys_get_temp_dir(), 'mcp'));
		$this->apps = $this->createMock(IAppManager::class);
		// Bound by reference on purpose: a test flips $this->enabled to simulate an app being turned off.
		$enabled = &$this->enabled;
		$this->apps->method('isEnabledForUser')->willReturnCallback(function (string $app) use (&$enabled): bool {
			return in_array($app, $enabled, true);
		});
		$this->apps->method('isEnabledForAnyone')->willReturnCallback(fn (string $app): bool => $this->ocrActive && $app === 'workflow_ocr');
		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn('alice');
		$this->users = $this->createMock(IUserManager::class);
		$this->users->method('get')->willReturnCallback(fn (string $uid) => $uid === 'alice' ? $this->user : null);
		$this->time = $this->createMock(ITimeFactory::class);
		$this->time->method('getTime')->willReturn(1790000000);
		$db = $this->createMock(IDBConnection::class);
		$this->batches = new InMemoryBatchStore($db);
		$db->method('escapeLikeParameter')->willReturnCallback(fn (string $s) => addcslashes($s, '\\_%'));
		$this->config = new InMemoryConfig();
		$config = $this->config->mock($this);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRouteAbsolute')->willReturnCallback(function (string $route, array $args = []): string {
			$this->issued[$route][] = (string)($args['token'] ?? '');
			return 'https://cloud.test/apps/mcp/' . ($args['token'] ?? '');
		});

		$access = new NodeAccessInfo(FakeUsers::manager($this, FakeUsers::DEFAULTS), $this->tree->shareManager());
		$extractor = new TextExtractor($this->temp, new FileReadLimit($config));
		$this->locks = new FakeLockManager();
		$locks = $this->locks->service($this);
		$backup = new FileBackup($this->apps, $this->users, $this->time, $config, $this->visibilityGuard, $locks);
		// Absent key: mode off. The same gate is shared so a later key is visible at every boundary.
		$gate = AbsentFileTypePolicy::gate($this);
		$guard = new SharedWriteGuard($access);
		$commit = new ContentCommit($gate, $access, $this->tree->unchangedWrite(), $locks, $this->visibilityGuard);
		$plans = new ContentWritePlan($guard, $access, $locks);
		$versionContainer = $this->createMock(\Psr\Container\ContainerInterface::class);
		$versionRestore = new VersionRestore($this->apps, $this->users, $gate, $access, $versionContainer, $this->tree->unchangedWrite(), $locks, null);
		$this->previewManager = $this->createMock(IPreview::class);
		$this->tagManager = $this->createMock(ISystemTagManager::class);
		$this->tagMapper = $this->createMock(ISystemTagObjectMapper::class);
		$this->logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$this->filenames = new FakeFilenameValidator();
		$this->creationLogger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$checkout = new CheckoutService($urls, $config, $this->time, new TokenHasher($config), $this->store, $this->apps, $this->users);
		$imageTools = FilesImageWiring::build(
			$this->previewManager,
			$access,
			$config,
			$this->tagManager,
			$this->tagMapper,
			$this->users,
			$this->logger,
			$this->createMock(\Psr\Container\ContainerInterface::class),
			$db,
			$this->visibilityGuard,
		);
		$this->module = \OCA\Mcp\Tests\Unit\Tools\Files\FilesCatalogWiring::module(
			$root,
			$extractor,
			$backup,
			$this->users,
			$db,
			$access,
			$guard,
			$checkout,
			new VersionTools($this->apps, $this->users, $backup, $access, $versionContainer, $locks, null, $versionRestore),
			\OCA\Mcp\Tests\Unit\Tools\Files\FilesCatalogWiring::reorganization($access, new SharedWriteGuard($access), $this->report(), $this->users, $this->visibilityGuard, $locks, \OCA\Mcp\Tests\Unit\Tools\Files\CopyMovePolicyFixture::guard($this)),
			new MovePlanner((\OCA\Mcp\Tests\Unit\Tools\Files\FilesCatalogWiring::reorganization($access, new SharedWriteGuard($access), $this->report(), $this->users, $this->visibilityGuard, $locks, \OCA\Mcp\Tests\Unit\Tools\Files\CopyMovePolicyFixture::guard($this)))->copyMoveContext(), $access, new SharedWriteGuard($access), $this->visibilityGuard),
			$this->batchStore ?? $this->batches,
			$this->time,
			$imageTools,
			new OcrSupport($this->apps),
			$this->visibilityGuard,
			...$this->sharing($urls),
			creation: new FileCreation($access, new SharedWriteGuard($access), $checkout, $this->filenames,
				$this->visibilityGuard ?? new \OCA\Mcp\Access\ResourceScope\FilesAccessGuard($config, $this->tagMapper, $this->visibilityRoot()), $this->creationLogger, $locks, fileTypes: \OCA\Mcp\Tests\Unit\Access\FileTypes\FileTypePolicyFixture::off($this), backupLocation: new \OCA\Mcp\Platform\Backups\BackupLocation($this->createMock(\OCA\Mcp\Platform\Backups\BackupSettingsDocument::class)), exclusive: $this->tree->exclusiveCreation($config)),
			locks: $locks,
			fileTypes: \OCA\Mcp\Tests\Unit\Access\FileTypes\FileTypePolicyFixture::off($this),
			editFile: new EditFileHandler(new \OCA\Mcp\Modules\Files\Extraction\ToolTextContent($extractor), $guard, $plans, $commit, $gate, new \OCA\Mcp\Modules\Files\Writing\PlannedOriginal(new \OCA\Mcp\Mcp\Confirmation\PlanState($config)), $locks, $this->visibilityGuard),
			replaceFile: new ReplaceFileHandler(new \OCA\Mcp\Modules\Files\Extraction\ToolTextContent($extractor), $guard, $plans, $commit, $gate, new \OCA\Mcp\Modules\Files\Writing\PlannedOriginal(new \OCA\Mcp\Mcp\Confirmation\PlanState($config)), $locks, $this->visibilityGuard),
			restoreVersion: new RestoreVersionHandler($access, $guard, $gate, $locks, $this->visibilityGuard),
			writes: $this->tree->unchangedWrite(),
		);
	}

	/**
	 * The sharing services of files_list_shares, files_share and files_unshare over {@see self::$shares}, with the same tree and guard.
	 *
	 * The accounts and groups they know are {@see self::$people} and {@see self::$groups}, read at call time so a test
	 * can add one; the grants are in {@see self::$sharePolicy}, all denied but read, as on a fresh install.
	 *
	 * @return array{shareLister: \OCA\Mcp\Modules\Files\Sharing\ShareLister, shareWriter: \OCA\Mcp\Modules\Files\Sharing\ShareWriter, shareRemover: \OCA\Mcp\Modules\Files\Sharing\ShareRemover}
	 */
	private function sharing(IURLGenerator $urls): array {
		$this->shares = new \OCA\Mcp\Tests\Unit\Tools\Files\Sharing\FakeShares($this);
		$this->sharePolicy = \OCA\Mcp\Tests\Unit\InMemoryConfig::policy($this->config->mock($this), new \OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore());
		$accounts = $this->createMock(IUserManager::class);
		$accounts->method('get')->willReturnCallback(function (string $uid): ?IUser {
			if (!isset($this->people[$uid])) {
				return null;
			}
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			$user->method('getDisplayName')->willReturn($this->people[$uid]);
			return $user;
		});
		$groups = $this->createMock(\OCP\IGroupManager::class);
		$groups->method('get')->willReturnCallback(function (string $gid): ?\OCP\IGroup {
			if (!isset($this->groups[$gid])) {
				return null;
			}
			$group = $this->createMock(\OCP\IGroup::class);
			$group->method('getGID')->willReturn($gid);
			$group->method('getDisplayName')->willReturn($this->groups[$gid]['name']);
			$group->method('inGroup')->willReturnCallback(fn (IUser $user): bool => in_array($user->getUID(), $this->groups[$gid]['members'], true));
			return $group;
		});
		$groups->method('getUserGroupIds')->willReturnCallback(fn (IUser $user): array => array_keys(array_filter(
			$this->groups, fn (array $group): bool => in_array($user->getUID(), $group['members'], true))));
		$manager = $this->shares->manager();
		$talk = $this->createMock(\OCA\Mcp\Access\ResourceScope\TalkObjectScope::class);
		$talk->method('allows')->willReturn(true);
		$roomShares = new \OCA\Mcp\Modules\Files\Sharing\RoomShareScope($talk);
		$access = new \OCA\Mcp\Modules\Files\Sharing\ShareAccess($manager, $this->sharePolicy, $this->visibilityGuard ?? $this->shares->guardShowingAll(), $roomShares);
		$recipients = new \OCA\Mcp\Modules\Files\Sharing\ShareRecipientResolver($accounts, $groups);
		$formatter = new \OCA\Mcp\Modules\Files\Sharing\ShareFormatter($recipients, $urls);
		$this->shareLogger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$states = new \OCA\Mcp\Mcp\Confirmation\PlanState($this->config->mock($this));
		$zones = new \OCA\Mcp\Platform\Time\UserTimezone($this->config->mock($this));
		$rules = new \OCA\Mcp\Modules\Files\Sharing\ShareServerRules($manager, $accounts, $groups);
		$expiry = new \OCA\Mcp\Modules\Files\Sharing\ShareExpiry($manager, $this->time);
		return [
			'shareLister' => new \OCA\Mcp\Modules\Files\Sharing\ShareLister($access, $formatter),
			'shareWriter' => new \OCA\Mcp\Modules\Files\Sharing\ShareWriter($access, $recipients, $formatter, $this->shareLogger, $this->linkPassword(), $states,
				new \OCA\Mcp\Modules\Files\Sharing\RecipientShareChange($access, $rules, $expiry, $manager, $zones),
				new \OCA\Mcp\Modules\Files\Sharing\LinkShareChange($access, $rules, $expiry, $manager, $zones),
				new \OCA\Mcp\Modules\Files\Sharing\ShareCoreWrite($manager, $this->shareLogger)),
			'shareRemover' => new \OCA\Mcp\Modules\Files\Sharing\ShareRemover($access, $recipients, $manager, $this->shareLogger, $states, $roomShares),
		];
	}

	/**
	 * The link password generator over {@see self::$linkPasswords}, {@see self::$refuseAllPasswords} and
	 * {@see self::$passwordPolicyFailure}, read at call time, with a reproducible ISecureRandom as the fallback and the
	 * logger of the share writer.
	 */
	private function linkPassword(): \OCA\Mcp\Modules\Files\Sharing\LinkPassword {
		$events = $this->createMock(\OCP\EventDispatcher\IEventDispatcher::class);
		$events->method('dispatchTyped')->willReturnCallback(function (object $event): void {
			if ($event instanceof \OCP\Security\Events\GenerateSecurePasswordEvent && $this->linkPasswords !== []) {
				$event->setPassword(array_shift($this->linkPasswords));
			}
			if ($event instanceof \OCP\Security\Events\ValidatePasswordPolicyEvent && $this->passwordPolicyFailure !== null) {
				throw ($this->passwordPolicyFailure)($event->getPassword());
			}
			if ($event instanceof \OCP\Security\Events\ValidatePasswordPolicyEvent && $this->refuseAllPasswords) {
				throw new \OCP\HintException('Password is too weak', 'Password is too weak');
			}
		});
		return new \OCA\Mcp\Modules\Files\Sharing\LinkPassword($events, new \OCA\Mcp\Tests\Unit\Tools\Files\Sharing\FakeSecureRandom(), $this->shareLogger);
	}

	/** The post-condition report, wired against the same version and share doubles the module uses. */
	protected function report(): MoveReport {
		$manager = new class {
			/** @return list<object> an empty version list */
			public function getVersionsForFile(): array {
				return [];
			}
		};
		return new MoveReport($this->createMock(\Psr\Container\ContainerInterface::class), $this->tree->shareManager(), $this->apps);
	}

	/**
	 * Runs a confirmed tool the way the registry does: the published schema first, then the module.
	 *
	 * The registry is what refuses an unconfirmed write, and {@see WriteGateContractTest} covers that refusal
	 * for every module; here the call goes straight to the module so a test can state what the write does
	 * without repeating the confirmation on every line. The tools of {@see self::STATEFUL_PLANS} get the plan_state of
	 * their plan, read just before, unless the test gives one.
	 *
	 * A plan that refuses never answers for the confirmed call: production sends the confirmed call straight to the
	 * write, which has to refuse on its own. So a refused plan gives {@see self::UNPLANNED_STATE}, and the write is
	 * what the test sees — a write that skipped a check would answer "the plan changed" or write, never the refusal.
	 */
	protected function tool(string $name, array $arguments = []): array {
		if (in_array($name, self::STATEFUL_PLANS, true) && !array_key_exists(\OCA\Mcp\Mcp\Confirmation\PlanState::ARGUMENT, $arguments)) {
			// These confirm only the state their plan showed: like the model, the test reads the plan first and gives
			// its plan_state back. A test about a changed state or a missing one passes plan_state itself.
			try {
				$state = $this->plan($name, $arguments)[\OCA\Mcp\Mcp\Confirmation\PlanState::ARGUMENT];
			} catch (ToolFailure|\InvalidArgumentException) {
				$state = self::UNPLANNED_STATE;
			}
			$arguments[\OCA\Mcp\Mcp\Confirmation\PlanState::ARGUMENT] = $state;
		}
		if (in_array($name, self::FOLDER_MOVES, true) && !array_key_exists(\OCA\Mcp\Mcp\Confirmation\PlanState::ARGUMENT, $arguments)
			&& \OCA\Mcp\Modules\Files\Reorganization\FolderExposureGate::active($this->visibilityGuard)) {
			try {
				$arguments += array_intersect_key($this->plan($name, $arguments), [\OCA\Mcp\Mcp\Confirmation\PlanState::ARGUMENT => true]);
			} catch (ToolFailure|\InvalidArgumentException) {
				// The confirmed call has to refuse on its own, without any plan_state.
			}
		}
		return $this->module->call($name, $this->validated($name, $arguments), 'alice');
	}

	/** @return string the plan_state the plan of a stateful write gives right now, for a test that changes things after it */
	protected function stateOf(string $name, array $arguments): string {
		return $this->plan($name, $arguments)[\OCA\Mcp\Mcp\Confirmation\PlanState::ARGUMENT];
	}

	/** @return array<string, mixed> the decoded JSON of the plan of a write */
	protected function plan(string $name, array $arguments = []): array {
		return $this->module->preview($name, $this->validated($name, $arguments), 'alice');
	}

	/**
	 * @param string $name tool name
	 * @param array<string, mixed> $arguments arguments of the test
	 * @return array<string, mixed> the arguments validated against the schema the client sees
	 */
	protected function validated(string $name, array $arguments): array {
		foreach ($this->module->definitions() as $definition) {
			if ($definition['name'] === $name) {
				return ArgumentValidator::validate(WriteGate::publish($definition)['inputSchema'], $arguments);
			}
		}
		$this->fail("no tool $name");
	}

	/** @return array<string, mixed> the decoded JSON of a tool result */
	protected function json(string $name, array $arguments = []): array {
		return json_decode($this->tool($name, $arguments)['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
	}

	/** @return string the message of the ToolFailure the tool raised */
	protected function failure(string $name, array $arguments): string {
		try {
			$this->tool($name, $arguments);
		} catch (ToolFailure $e) {
			return $e->getMessage();
		}
		$this->fail("$name did not fail");
	}

	/** @return string the last download token handed out */
	protected function downloadToken(): string {
		return $this->lastToken('mcp.checkout.download');
	}

	/** @return string the last upload token handed out */
	protected function uploadToken(): string {
		return $this->lastToken('mcp.checkout.upload');
	}

	/** @return string the last token minted for a route */
	protected function lastToken(string $route): string {
		$tokens = $this->issued[$route] ?? [];
		$this->assertNotSame([], $tokens, "no token issued for $route");
		return (string)end($tokens);
	}

	/** @return CheckoutTokenStore the store type, for readers that need the class name */
	protected function storeClass(): string {
		return CheckoutTokenStore::class;
	}
}
