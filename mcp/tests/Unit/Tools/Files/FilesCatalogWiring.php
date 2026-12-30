<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Files;

use OCA\Mcp\Modules\Files\FilesModule;
use Psr\Container\ContainerInterface;

/** Autowires catalog work using exactly the legacy test's supplied services. */
final class FilesCatalogWiring implements ContainerInterface {
	private static ?\WeakMap $modules = null;
	private array $cache = [];
	private const TYPES = [
		'rootFolder' => \OCP\Files\IRootFolder::class,
		'extractor' => \OCA\Mcp\Modules\Files\Extraction\TextExtractor::class,
		'backup' => \OCA\Mcp\Modules\Files\Backups\FileBackup::class,
		'userManager' => \OCP\IUserManager::class,
		'db' => \OCP\IDBConnection::class,
		'accessInfo' => \OCA\Mcp\Platform\FileAccess\NodeAccessInfo::class,
		'guard' => \OCA\Mcp\Platform\FileAccess\SharedWriteGuard::class,
		'checkout' => \OCA\Mcp\Modules\Files\Checkout\CheckoutService::class,
		'versions' => \OCA\Mcp\Modules\Files\Integration\VersionTools::class,
		'reorganization' => \OCA\Mcp\Modules\Files\Reorganization\Reorganization::class,
		'planner' => \OCA\Mcp\Modules\Files\Reorganization\MovePlanner::class,
		'batches' => \OCA\Mcp\Modules\Files\Reorganization\BatchStore::class,
		'time' => \OCP\AppFramework\Utility\ITimeFactory::class,
		'images' => \OCA\Mcp\Modules\Files\Images\ImageTools::class,
		'ocr' => \OCA\Mcp\Modules\Files\Images\OcrSupport::class,
		'visibilityGuard' => \OCA\Mcp\Access\ResourceScope\FilesAccessGuard::class,
		'appManager' => \OCP\App\IAppManager::class,
		'ftsManager' => \OCP\FullTextSearch\IFullTextSearchManager::class,
		'timezone' => \OCA\Mcp\Platform\Time\UserTimezone::class,
		'shareLister' => \OCA\Mcp\Modules\Files\Sharing\ShareLister::class,
		'shareWriter' => \OCA\Mcp\Modules\Files\Sharing\ShareWriter::class,
		'shareRemover' => \OCA\Mcp\Modules\Files\Sharing\ShareRemover::class,
		'creation' => \OCA\Mcp\Modules\Files\Creation\FileCreation::class,
		'locks' => \OCA\Mcp\Platform\FileAccess\LockAwareWrite::class,
		'fileTypes' => \OCA\Mcp\Access\FileTypes\FileTypeGuard::class,
		'editFile' => \OCA\Mcp\Modules\Files\Editing\EditFileHandler::class,
		'replaceFile' => \OCA\Mcp\Modules\Files\Editing\ReplaceFileHandler::class,
		'restoreVersion' => \OCA\Mcp\Modules\Files\Editing\RestoreVersionHandler::class,
		'backupLocation' => \OCA\Mcp\Platform\Backups\BackupLocation::class,
		'backupPlan' => \OCA\Mcp\Modules\Files\Backups\BackupPlan::class,
		'deleteFile' => \OCA\Mcp\Modules\Files\Deletion\DeleteFileHandler::class,
		'actorRoot' => \OCA\Mcp\Platform\FileAccess\ActorRoot::class,
		'writes' => \OCA\Mcp\Modules\Files\Writing\UnchangedWrite::class,
	];
	/**
	 * Resolve the focused reorganization graph with the historical test's exact doubles.
	 *
	 * @param \OCA\Mcp\Platform\FileAccess\NodeAccessInfo $access Ownership descriptions.
	 * @param \OCA\Mcp\Platform\FileAccess\SharedWriteGuard $guard Shared-content confirmation.
	 * @param \OCA\Mcp\Modules\Files\Integration\MoveReport $report Native versions and shares.
	 * @param \OCP\IUserManager $userManager Existing user lookup.
	 * @param \OCA\Mcp\Access\ResourceScope\FilesAccessGuard|null $visibilityGuard Visibility boundary.
	 * @param \OCA\Mcp\Platform\FileAccess\LockAwareWrite|null $locks Existing lock service.
	 * @param \OCA\Mcp\Access\FileTypes\FileTypeGuard|null $fileTypes Existing final-name policy.
	 * @param \OCA\Mcp\Platform\Backups\BackupLocation|null $backupLocation Existing reservation names.
	 * @return \OCA\Mcp\Modules\Files\Reorganization\Reorganization Real focused composition.
	 */
	public static function reorganization(
		\OCA\Mcp\Platform\FileAccess\NodeAccessInfo $access,
		\OCA\Mcp\Platform\FileAccess\SharedWriteGuard $guard,
		\OCA\Mcp\Modules\Files\Integration\MoveReport $report,
		\OCP\IUserManager $userManager,
		?\OCA\Mcp\Access\ResourceScope\FilesAccessGuard $visibilityGuard = null,
		?\OCA\Mcp\Platform\FileAccess\LockAwareWrite $locks = null,
		?\OCA\Mcp\Access\FileTypes\FileTypeGuard $fileTypes = null,
		?\OCA\Mcp\Platform\Backups\BackupLocation $backupLocation = null,
		?\OCA\Mcp\Modules\Files\Reorganization\CrossStorageAccess $crossStorage = null,
		?\OCA\Mcp\Modules\Files\Reorganization\CrossStoragePlan $crossStoragePlan = null,
	): \OCA\Mcp\Modules\Files\Reorganization\Reorganization {
		return (new self([
			\OCA\Mcp\Platform\FileAccess\NodeAccessInfo::class => $access,
			\OCA\Mcp\Platform\FileAccess\SharedWriteGuard::class => $guard,
			\OCA\Mcp\Modules\Files\Integration\MoveReport::class => $report,
			\OCP\IUserManager::class => $userManager,
			\OCA\Mcp\Access\ResourceScope\FilesAccessGuard::class => $visibilityGuard,
			\OCA\Mcp\Platform\FileAccess\LockAwareWrite::class => $locks,
			\OCA\Mcp\Access\FileTypes\FileTypeGuard::class => $fileTypes,
			\OCA\Mcp\Platform\Backups\BackupLocation::class => $backupLocation,
			\OCA\Mcp\Modules\Files\Reorganization\CrossStorageAccess::class => $crossStorage,
			\OCA\Mcp\Modules\Files\Reorganization\CrossStoragePlan::class => $crossStoragePlan,
		]))->get(\OCA\Mcp\Modules\Files\Reorganization\Reorganization::class);
	}
	private function __construct(private array $services) {
	}

	public static function module(
		\OCP\Files\IRootFolder $rootFolder,
		\OCA\Mcp\Modules\Files\Extraction\TextExtractor $extractor,
		\OCA\Mcp\Modules\Files\Backups\FileBackup $backup,
		\OCP\IUserManager $userManager,
		\OCP\IDBConnection $db,
		\OCA\Mcp\Platform\FileAccess\NodeAccessInfo $accessInfo,
		\OCA\Mcp\Platform\FileAccess\SharedWriteGuard $guard,
		\OCA\Mcp\Modules\Files\Checkout\CheckoutService $checkout,
		\OCA\Mcp\Modules\Files\Integration\VersionTools $versions,
		\OCA\Mcp\Modules\Files\Reorganization\Reorganization $reorganization,
		\OCA\Mcp\Modules\Files\Reorganization\MovePlanner $planner,
		\OCA\Mcp\Modules\Files\Reorganization\BatchStore $batches,
		\OCP\AppFramework\Utility\ITimeFactory $time,
		\OCA\Mcp\Modules\Files\Images\ImageTools $images,
		\OCA\Mcp\Modules\Files\Images\OcrSupport $ocr,
		?\OCA\Mcp\Access\ResourceScope\FilesAccessGuard $visibilityGuard = null,
		?\OCP\App\IAppManager $appManager = null,
		?\OCP\FullTextSearch\IFullTextSearchManager $ftsManager = null,
		?\OCA\Mcp\Platform\Time\UserTimezone $timezone = null,
		?\OCA\Mcp\Modules\Files\Sharing\ShareLister $shareLister = null,
		?\OCA\Mcp\Modules\Files\Sharing\ShareWriter $shareWriter = null,
		?\OCA\Mcp\Modules\Files\Sharing\ShareRemover $shareRemover = null,
		?\OCA\Mcp\Modules\Files\Creation\FileCreation $creation = null,
		?\OCA\Mcp\Platform\FileAccess\LockAwareWrite $locks = null,
		?\OCA\Mcp\Access\FileTypes\FileTypeGuard $fileTypes = null,
		?\OCA\Mcp\Modules\Files\Editing\EditFileHandler $editFile = null,
		?\OCA\Mcp\Modules\Files\Editing\ReplaceFileHandler $replaceFile = null,
		?\OCA\Mcp\Modules\Files\Editing\RestoreVersionHandler $restoreVersion = null,
		?\OCA\Mcp\Platform\Backups\BackupLocation $backupLocation = null,
		?\OCA\Mcp\Modules\Files\Backups\BackupPlan $backupPlan = null,
		?\OCA\Mcp\Modules\Files\Deletion\DeleteFileHandler $deleteFile = null,
		?\OCA\Mcp\Platform\FileAccess\ActorRoot $actorRoot = null,
		?\OCA\Mcp\Modules\Files\Writing\UnchangedWrite $writes = null
	): FilesModule {
		$values = get_defined_vars();
		$services = [];
		foreach (self::TYPES as $name => $type) { $services[$type] = $values[$name]; }
		return (new self($services))->buildModule();
	}
	private function buildModule(): FilesModule {
		$module = new FilesModule($this);
		self::$modules ??= new \WeakMap();
		self::$modules[$module] = $this;
		return $module;
	}
	public static function of(FilesModule $module): self { return self::$modules[$module]; }
	public function named(string $name): mixed { return $this->get(self::TYPES[$name]); }
	public static function replacing(FilesModule $module, array $overrides): FilesModule {
		return (new self($overrides + self::of($module)->services))->buildModule();
	}
	public function get(string $id): mixed {
		if (array_key_exists($id, $this->services)) { return $this->services[$id]; }
		if (isset($this->cache[$id])) { return $this->cache[$id]; }
		// The actor's native favorites: none unless a test gives its own FakeFavorites.
		if ($id === \OCP\ITagManager::class) { return $this->cache[$id] = new FakeFavorites(); }
		// Seals the page cursors, as the instance's native encryption does.
		if ($id === \OCP\Security\ICrypto::class) { return $this->cache[$id] = new \OCA\Mcp\Tests\Unit\Modules\Files\SealingCrypto(); }
		// Request services of the folder moves, as the server container of FakeTree answers them.
		if (in_array($id, [\OCP\EventDispatcher\IEventDispatcher::class, \OCP\Files\Mount\IMountManager::class, \OCP\Lock\ILockingProvider::class, \OCP\IConfig::class], true)) { return \OC::$server->get($id); }
		if ($id === \OCA\Mcp\Access\Visibility\HiddenTagAssignments::class) { return $this->cache[$id] = new \OCA\Mcp\Access\Visibility\HiddenTagAssignments(\OC::$server->get(\OCP\SystemTag\ISystemTagObjectMapper::class)); }
		if ($id === \OCA\Mcp\Mcp\Confirmation\PlanState::class) { return $this->cache[$id] = new \OCA\Mcp\Mcp\Confirmation\PlanState($this->get(\OCP\IConfig::class)); }
		if (!$this->has($id)) { throw new \LogicException('Unexpected Files test service ' . $id); }
		$r = new \ReflectionClass($id);
		$args = [];
		foreach ($r->getConstructor()?->getParameters() ?? [] as $p) {
			$t = $p->getType();
			if ($t instanceof \ReflectionNamedType && !$t->isBuiltin()) { $args[] = $this->get($t->getName()); }
			elseif ($p->isDefaultValueAvailable()) { $args[] = $p->getDefaultValue(); }
			else { throw new \LogicException('Unresolved Files argument ' . $id . '::' . $p->getName()); }
		}
		return $this->cache[$id] = $r->newInstanceArgs($args);
	}
	public function has(string $id): bool {
		return array_key_exists($id, $this->services) || $id === \OCP\ITagManager::class || (str_starts_with($id, 'OCA\\Mcp\\Modules\\Files\\') && class_exists($id) && (new \ReflectionClass($id))->isInstantiable());
	}
}
