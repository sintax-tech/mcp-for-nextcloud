<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Modules\Tables\Applications\{ApplicationPlan, ApplicationPreview, ApplicationReader, ApplicationWriter};
use OCA\Mcp\Modules\Tables\Checking\{TableParents, TableReferences, TableScope};
use OCA\Mcp\Modules\Tables\Integration\{ApplicationNative, SchemaServices, TableMetadataServices, TableQueryScope, TablesServices};
use OCA\Mcp\Modules\Tables\{TablesModule, TablesSessionGuard};
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** In-memory ContextService, native permissions and shares used through the real application adapter. */
final class ApplicationHarness {
	public array $context = ['id' => 5, 'name' => 'Planning', 'iconName' => 'apps', 'description' => '',
		'owner' => 'alice', 'ownerType' => 0, 'nodes' => [], 'pages' => [], 'sharing' => []];
	public array $shares = [];
	public array $moreContexts = [];
	public array $titles = [];
	public array $foreign = [];
	public array $viewColumns = [];
	public array $viewFilters = [];
	public array $viewSorts = [];
	public array $missingViews = [];
	public array $brokenViews = [];
	public array $columnMetadata = [];
	public string $version = '2.5.0';
	public bool $sessionAllowed = true;
	public bool $iconsAvailable = true;
	public ?\Closure $afterWrite = null;
	public bool $visible = true;
	public bool $manageContext = true;
	public bool $skipItem = false;
	public bool $failWrite = false;
	public array $unmanaged = [];
	public array $unreadable = [];
	public ?array $scope = null;
	public int $writes = 0;
	public ?array $lastNodes = null;

	/** @param int $id Application ID. @param string $uid Caller. @return object Native application entity double. */
	public function findById(int $id, string $uid): object {
		if (!$this->visible || $id !== 5 || $uid !== 'alice') throw new \OCP\AppFramework\Db\DoesNotExistException('Fixture row is missing');
		return self::entity($this->context);
	}

	/** @param string $uid Caller. @return list<object> Native visible applications. */
	public function findAll(string $uid): array { return $this->visible ? [$this->findById(5, $uid), ...array_map(self::entity(...), $this->moreContexts)] : []; }

	/** @param int $id Context ID. @param string $uid Caller. @return bool Whether the actor manages the application. */
	public function canManageContextById(int $id, string $uid): bool { return $id === 5 && $uid === 'alice' && $this->manageContext; }

	/** @param int $type Native kind. @param int $id Node ID. @param string $uid Caller. @return bool Whether the actor can access it. */
	public function canAccessNodeById(int $type, int $id, string $uid): bool { return $uid === 'alice' && !in_array($id, $this->unreadable, true); }

	/** @param int $type Native kind. @param int $id Node ID. @param string $uid Caller. @return bool Whether the actor can grant it through the application. */
	public function canManageNodeById(int $type, int $id, string $uid): bool { return $uid === 'alice' && !in_array($id, $this->unmanaged, true); }

	/** @param string $type Node type. @param int $id Context ID. @param string $uid Caller. @return list<object> Native shares of the application. */
	public function audiences(string $type, int $id, string $uid): array {
		return $type === 'context' && $id === 5 && $uid === 'alice' ? array_map(self::entity(...), $this->shares) : [];
	}

	/** @param string $name Native name. @param string $icon Icon. @param string $description Description. @param array $nodes Ordered items. @param string $uid Owner. @param int $ownerType Native owner kind. @return object Created context. */
	public function create(string $name, string $icon, string $description, array $nodes, string $uid, int $ownerType): object {
		$this->context['owner'] = $uid;
		return $this->update(5, $uid, $name, $icon, $description, $nodes);
	}

	/** @param int $id Context ID. @param string $uid Actor. @param string|null $name Changed name. @param string|null $icon Changed icon. @param string|null $description Changed description. @param array|null $nodes Replace or preserve items. @return object Native updated context. */
	public function update(int $id, string $uid, ?string $name, ?string $icon, ?string $description, ?array $nodes): object {
		$this->writes++;
		$this->lastNodes = $nodes;
		if ($this->failWrite) throw new \RuntimeException('PRIVATE NATIVE ERROR');
		$this->context = array_filter(['name' => $name, 'iconName' => $icon, 'description' => $description],
			static fn (?string $value): bool => $value !== null) + $this->context;
		if ($nodes !== null) $this->setNodes($this->skipItem ? array_slice($nodes, 0, -1) : $nodes);
		if ($this->afterWrite !== null) ($this->afterWrite)($this);
		return self::entity($this->context);
	}

	/** @param array $nodes Ordered native replacement. @return void */
	public function setNodes(array $nodes): void {
		$relations = $content = [];
		foreach (array_values($nodes) as $i => $node) {
			$rel = 30 + $i;
			$relations[$rel] = ['id' => $rel, 'node_id' => $node['id'], 'node_type' => $node['type'], 'permissions' => $node['permissions']];
			$content[55 + $i] = ['order' => 10 * ($i + 1), 'node_rel_id' => $rel];
		}
		$this->context['nodes'] = array_reverse($relations, true);
		$this->context['pages'] = [6 => ['id' => 6, 'page_type' => 'startpage', 'content' => $content]];
	}

	/** @param TestCase $test Mock owner. @param PlanState $tokens Signed-state configuration. @return array Public application services. */
	public function services(TestCase $test, PlanState $tokens): array {
		$app = $test->getMockBuilder(IAppManager::class)->disableOriginalConstructor()->getMock();
		$app->method('getAppPath')->willReturnCallback(fn (): string => __DIR__ . '/../../../fixtures/' . ($this->iconsAvailable ? 'tables-applications' : 'unknown'));
		$tables = $test->getMockBuilder(TablesServices::class)->disableOriginalConstructor()->getMock();
		$tables->method('version')->willReturnCallback(fn (): string => $this->version);
		$tables->method('contextService')->willReturn($this);
		$services = $test->getMockBuilder(SchemaServices::class)->disableOriginalConstructor()->getMock();
		$service = new class($this) {
			public function __construct(private ApplicationHarness $harness) {}
			public function findAll(string $type, int $id, string $uid): array { return $this->harness->audiences($type, $id, $uid); }
		};
		$services->method('get')->willReturnCallback(fn (string $key): object => match ($key) {
			'shares' => $service,
			'tableMapper' => $this->mapper('table'),
			'viewMapper' => $this->mapper('view'),
			default => $this,
		});
		$services->method('nodeType')->willReturnCallback(static fn (string $kind): int => $kind === 'table' ? 0 : 1);
		$guard = $test->getMockBuilder(TablesSessionGuard::class)->disableOriginalConstructor()->getMock();
		$guard->method('assertCaller')->willReturnCallback(function (): void {
			if (!$this->sessionAllowed) throw new \OCA\Mcp\Mcp\Tools\Results\ToolFailure('Session mismatch');
		});
		$policy = $test->getMockBuilder(GrantPolicy::class)->disableOriginalConstructor()->getMock();
		$policy->method('scopeItems')->willReturnCallback(fn (): ?array => $this->scope);
		$scope = new TableScope($policy);
		$parents = $test->getMockBuilder(TableParents::class)->disableOriginalConstructor()->getMock();
		$parents->method('tableOf')->willReturnCallback(static fn (string $uid, string $type, int $id): int => $id);
		$references = new TableReferences($scope, $parents);
		$metadata = $test->getMockBuilder(TableMetadataServices::class)->getMock();
		$metadata->method('get')->willReturnCallback(fn (string $key): object => $this->mapper($key));
		$native = new ApplicationNative($tables, $services, $guard, $app, new TableQueryScope($references, $metadata));
		$plans = new ApplicationPlan($native, $references, $scope, $tokens);
		return [ApplicationPreview::class => new ApplicationPreview($plans), ApplicationWriter::class => new ApplicationWriter($plans, $native, $references),
			ApplicationReader::class => new ApplicationReader($native, $references)];
	}

	/** @param TestCase $test Mock owner. @param PlanState $tokens Signed-state configuration. @return TablesModule Catalog with the real tool adapters. */
	public function module(TestCase $test, PlanState $tokens): TablesModule {
		return new TablesModule(new class($this->services($test, $tokens)) implements ContainerInterface {
			public function __construct(private array $services) {}
			public function has(string $id): bool { return isset($this->services[$id]) || str_starts_with($id, 'OCA\\Mcp\\Modules\\Tables\\Tools\\'); }
			public function get(string $id): object {
				if (isset($this->services[$id])) return $this->services[$id];
				$class = new \ReflectionClass($id);
				return $class->newInstanceArgs(array_map(fn (\ReflectionParameter $p): object => $this->get($p->getType()->getName()),
					$class->getConstructor()->getParameters()));
			}
		});
	}

	/** @param string $kind Kind of entity to resolve. @return object Native mapper double. */
	private function mapper(string $kind): object {
		return new class($this, $kind) {
			public function __construct(private ApplicationHarness $rig, private string $kind) {}
			public function find(int $id): object {
				if ($this->kind === 'view' && in_array($id, $this->rig->missingViews, true)) {
					throw new \OCP\AppFramework\Db\DoesNotExistException('Fixture row is missing');
				}
				if ($this->kind === 'view' && in_array($id, $this->rig->brokenViews, true)) {
					throw new \RuntimeException('Mapper failure');
				}
				return new class($this->rig, $id, $this->kind === 'column') {
					public function __construct(private ApplicationHarness $rig, private int $id, private bool $columns) {}
					public function getTitle(): string { return $this->rig->titles[$this->id] ?? 'Item ' . $this->id; }
					public function getOwnership(): string { return in_array($this->id, $this->rig->foreign, true) ? 'bob' : 'alice'; }
					public function getTableId(): int { return $this->id; }
					public function getColumnIds(): array { return $this->rig->viewColumns[$this->id] ?? []; }
					public function getFilterArray(): array { return $this->rig->viewFilters[$this->id] ?? []; }
					public function getSortArray(): array { return $this->rig->viewSorts[$this->id] ?? []; }
					public function jsonSerialize(): array { return $this->columns ? $this->rig->columnMetadata[$this->id] : []; }
				};
			}
		};
	}

	/** @param array $row Native serialized row. @return object Entity double. */
	private static function entity(array $row): object {
		return new class($row) {
			public function __construct(private array $row) {}
			public function jsonSerialize(): array { return $this->row; }
			public function getId(): int { return $this->row['id']; }
		};
	}
}
