<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Forms;

require_once __DIR__ . '/../../Tools/Forms/NativeFormsFixture.php';

use OCA\Mcp\Access\Guests\{ExternalStorageReading, GuestRestrictions, NativeGuests};
use OCA\Mcp\Access\ResourceScope\{EffectiveProtection, ProtectionScopeSnapshots};
use OCA\Mcp\Access\Visibility\VisibilityGuard;
use OCA\Mcp\Tests\Unit\Access\ResourceScope\FilesScopes;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Forms\Deletion\{DeleteFormFlow, DeleteFormHandler, DeleteFormPreview};
use OCA\Mcp\Modules\Forms\FormsModule;
use OCA\Mcp\Modules\Forms\Integration\{DeleteFormFiles, DeleteFormNative, FormsServices};
use OCA\Mcp\Modules\Forms\Presentation\DeleteFormMessages;
use OCA\Mcp\Modules\Forms\Tools\DeleteForm;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\{Folder, IRootFolder};
use OCP\Files\Storage\{ILockingStorage, IStorage};
use OCP\App\IAppManager;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Lock\LockedException;
use OCP\Lock\ILockingProvider;
use OCP\Share\IShare;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Synthetic Forms graph exercising the real read, storage lock, recheck and verification. */
final class DeleteFormHarness {
	public bool $exists = true;
	public bool $partial = false;
	public bool $lockHeld = false;
	public int $counts = 0;
	public ?int $respondAt = null;
	public array $calls = [];
	public array $matches = [];
	public array $nodes = [];
	public int $uploadId = 0;
	public bool $allowed = true;
	public bool $wrongIdentity = false;
	public bool $canDelete = true;
	public bool $canReadFiles = false;
	public bool $guestAllows = true;
	public bool $guestAllowsFiles = true;
	public string $sessionUser = 'alice';
	public string $version = '5.5.2';
	public bool $hidden = false;
	public bool $lockingEnabled = true;
	public bool $lockBusy = false;
	public bool $throwsOnDelete = false;
	public int $reads = 0;
	public int $opens = 0;
	public int $listings = 0;
	public ?int $closeAccessAtRead = null;
	public ?int $denyAtOpen = null;
	public ?int $addNodeAtListing = null;
	public ?\OCP\Files\Node $lateNode = null;
	public int $questionCount = 1;
	public int $questionSize = 0;
	public int $uploadCount = 1;
	public array $header = ['id' => 5, 'ownerId' => 'alice', 'state' => 1, 'title' => 'Trial', 'access' => [], 'fileId' => null, 'lockedBy' => null, 'lockedUntil' => null];
	public array $shares = [['id' => 7, 'shareType' => IShare::TYPE_LINK, 'shareWith' => 'secret-link', 'permissions' => ['submit']]];

	/** @return object Synthetic owner-only native form. */
	public function getFormIfAllowed(int $id): object {
		if (!in_array($id, [5, 6], true) || !$this->allowed) {
			throw new ToolFailure(DeleteFormMessages::refused());
		}
		$this->reads++;
		if ($this->reads === $this->closeAccessAtRead) {
			$this->header['state'] = 0;
		}
		return $this->findById($id);
	}

	/** @return object Unfiltered native readback. */
	public function findById(int $id): object {
		if ($id === 5 && !$this->exists) {
			throw new DoesNotExistException('gone');
		}
		return new class(['id' => $this->wrongIdentity ? 99 : $id] + $this->header) {
			public function __construct(private array $header) {}
			public function getId(): int { return $this->header['id']; }
			public function getOwnerId(): string { return $this->header['ownerId']; }
			public function getState(): int { return $this->header['state']; }
			public function read(): array { return $this->header; }
		};
	}

	/** @return list<object> Questions including removed ones. */
	public function findByForm(int $id, bool $deleted): array {
		if ($id === 5 && !$this->exists) {
			return [];
		}
		$rows = [];
		for ($i = 0; $i < $this->questionCount; $i++) {
			$text = $this->questionSize > 0 ? str_repeat('x', $this->questionSize) : "Question\u{202e}";
			$rows[] = new class(51 + $i, $text) {
				public function __construct(private int $id, private string $text) {}
				public function getId(): int { return $this->id; }
				public function read(): array { return ['id' => $this->id, 'order' => 0, 'text' => $this->text]; }
			};
		}
		return $rows;
	}

	/** @return list<object> Options. */
	public function findByQuestions(array $ids): array { return []; }
	/** @return list<array> Native share rows. */
	public function getShares(int $id): array { return $this->exists || $id === 6 ? $this->shares : []; }
	/** @return int Fresh count that can change at the final check. */
	public function countSubmissions(int $id): int { return (int)(++$this->counts === $this->respondAt); }

	/** @return list<object> Files IDs that native deletion will look up. */
	public function findByFormId(int $id): array {
		return $this->uploadId === 0 ? [] : array_fill(0, $this->uploadCount, new class($this->uploadId) {
			public function __construct(private int $id) {}
			public function getFileId(): int { return $this->id; }
		});
	}

	/** @param object $form Last owner-approved form. */
	public function deleteForm(object $form): void {
		$this->calls[] = [$form->getId(), $this->lockHeld];
		if ($this->throwsOnDelete) {
			throw new \RuntimeException('native backend unavailable');
		}
		$this->exists = $this->partial;
	}

	/** @return DeleteFormFlow Production flow backed by explicit native doubles. */
	public function flow(TestCase $test, PlanState $tokens): DeleteFormFlow {
		$locking = $test->getMockBuilder(ILockingProvider::class)->getMock();
		$storage = $test->getMockBuilder(DeleteFormLockingStorage::class)->getMock();
		$storage->method('instanceOfStorage')->willReturn(true);
		$storage->method('acquireLock')->with('files/Forms', ILockingProvider::LOCK_EXCLUSIVE, $locking)
			->willReturnCallback(function (): void {
				if ($this->lockBusy) {
					throw new LockedException('Forms');
				}
				$this->lockHeld = true;
			});
		$storage->method('releaseLock')->with('files/Forms', ILockingProvider::LOCK_EXCLUSIVE, $locking)
			->willReturnCallback(function (): void { $this->lockHeld = false; });
		$root = $test->getMockBuilder(Folder::class)->getMock();
		$root->method('getStorage')->willReturn($storage);
		$root->method('getInternalPath')->willReturn('files');
		$root->method('getRelativePath')->willReturnCallback(static fn (string $p): string => basename($p));
		$root->method('getById')->willReturnCallback(fn (int $id): array => $this->matches[$id] ?? []);
		$roots = $test->getMockBuilder(IRootFolder::class)->getMock();
		$roots->method('getUserFolder')->with('alice')->willReturn($root);
		$parent = $test->getMockBuilder(Folder::class)->getMock();
		$parent->method('getDirectoryListing')->willReturnCallback(function (): array {
			if (++$this->listings === $this->addNodeAtListing) {
				$this->nodes[] = $this->lateNode;
			}
			return $this->nodes;
		});
		$paths = new class($parent) {
			public function __construct(private Folder $parent) {}
			public function getFormsFolder(string $actor): Folder { return $this->parent; }
		};
		$settings = new InMemoryConfig();
		$settings->app['mcp']['service_enabled'] = '1';
		$settings->user['alice']['mcp'] = [\OCA\Mcp\Access\Grants\GrantPolicy::CONNECTED_KEY => '1', 'eligible' => '1', 'grant_forms_delete' => $this->canDelete ? '1' : '0',
			'grant_files_read' => $this->canReadFiles ? '1' : '0'];
		$settings->system['filelocking.enabled'] = $this->lockingEnabled;
		$config = $settings->mock($test);
		$policy = InMemoryConfig::resolver($config);
		$apps = $test->getMockBuilder(IAppManager::class)->getMock();
		$apps->method('isInstalled')->willReturn(true);
		$apps->method('isEnabledForUser')->willReturn(true);
		(new \ReflectionProperty($policy, 'apps'))->setValue($policy, $apps);
		$protection = $this->protection($test, $roots, $config);
		$files = new DeleteFormFiles($roots, $protection, $config, $locking);
		$session = $test->getMockBuilder(IUserSession::class)->getMock();
		$user = $test->getMockBuilder(IUser::class)->getMock();
		$user->method('getUID')->willReturnCallback(fn (): string => $this->sessionUser);
		$session->method('getUser')->willReturn($user);
		$guests = $test->getMockBuilder(GuestRestrictions::class)->disableOriginalConstructor()->getMock();
		$guests->method('allowsApp')->willReturnCallback(function (string $uid, string $app) use ($settings): bool {
			if ($app === 'forms' && ++$this->opens === $this->denyAtOpen) {
				$settings->user['alice']['mcp']['grant_forms_delete'] = '0';
			}
			return $app === 'files' ? $this->guestAllowsFiles : $this->guestAllows;
		});
		$forms = $test->getMockBuilder(FormsServices::class)->disableOriginalConstructor()->getMock();
		$forms->method('open')->willReturnCallback(fn (): array => ['service' => $this, 'mapper' => $this, 'version' => $this->version]);
		$container = $test->getMockBuilder(ContainerInterface::class)->getMock();
		$container->method('get')->willReturnCallback(fn (string $id): object =>
			$id === \OCA\Forms\Helper\FilePathHelper::class ? $paths : $this);
		$native = $test->getMockBuilder(DeleteFormNative::class)->onlyMethods(['container'])
			->setConstructorArgs([$forms, $session, $guests, $policy, $files])->getMock();
		$native->method('container')->willReturn($container);
		return new DeleteFormFlow($native, $tokens);
	}

	/** @return EffectiveProtection Real protection over the fixture's Files visibility. */
	private function protection(TestCase $test, IRootFolder $roots, \OCP\IConfig $config): EffectiveProtection {
		$guard = $test->getMockBuilder(VisibilityGuard::class)->disableOriginalConstructor()->getMock();
		$guard->method('isConfigurationValid')->willReturn(true);
		$guard->method('isVisible')->willReturnCallback(fn (): bool => !$this->hidden);
		$guard->method('explain')->willReturn(['reason' => VisibilityGuard::EXPLAINED_TAG_DIRECT]);
		$scope = FilesScopes::over($test, $guard, $roots, static fn (): ?array => null);
		$apps = $test->getMockBuilder(IAppManager::class)->getMock();
		$guests = $test->getMockBuilder(NativeGuests::class)->disableOriginalConstructor()->getMock();
		return new EffectiveProtection($guard, $scope, new ExternalStorageReading($apps, $guests),
			new ProtectionScopeSnapshots($scope, InMemoryConfig::state($config)));
	}

	/** @return FormsModule Module bound to the production deletion tool. */
	public function module(TestCase $test, PlanState $tokens): FormsModule {
		$flow = $this->flow($test, $tokens);
		$tool = new DeleteForm(new DeleteFormHandler($flow), new DeleteFormPreview($flow));
		return new FormsModule(new class($tool) implements ContainerInterface {
			public function __construct(private DeleteForm $tool) {}
			public function get(string $id): mixed { return $this->has($id) ? $this->tool : throw new \LogicException($id); }
			public function has(string $id): bool { return $id === DeleteForm::class; }
		});
	}
}

/** Core storage shape required by the transactional guard. */
interface DeleteFormLockingStorage extends IStorage, ILockingStorage {}
