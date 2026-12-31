<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState};
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Integration\{SchemaAction, SchemaGateway, SchemaNativeWriter, SchemaObservation, SchemaServices, SchemaTargetReader, TablesWriteCapabilities, UpdateViewAction, ViewRelationUse};
use OCA\Mcp\Modules\Tables\Presentation\{RelationMessages, SchemaMessages};
use OCA\Mcp\Modules\Tables\TablesSessionGuard;
use OCA\Mcp\Modules\Tables\Writing\SchemaFlow;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** The filter of a view that a relation uses stays the same for everyone, because Tables resolves it as the reader of the other table. */
final class ViewRelationUseTest extends TestCase {
	private SchemaPreparationScene $scene;

	/** @return void View 3 of alice's table 1 has a person column; table 9 is bob's and alice cannot open it. */
	protected function setUp(): void {
		$this->scene = new SchemaPreparationScene($this);
		$this->scene->shares = [];
		$this->scene->entities['table'] = [1 => new SchemaNativeEntity(['id' => 1, 'title' => 'Clients', 'ownership' => 'alice']),
			9 => new SchemaNativeEntity(['id' => 9, 'title' => 'Orders', 'ownership' => 'bob'])];
		$this->scene->entities['column'] = [2 => new SchemaNativeEntity(['id' => 2, 'tableId' => 1, 'title' => 'Owner', 'type' => 'usergroup', 'subtype' => '',
			'usergroupSelectUsers' => true, 'usergroupSelectGroups' => false, 'usergroupSelectTeams' => false, 'usergroupMultipleItems' => false])];
		$this->scene->entities['view'] = [3 => new SchemaNativeEntity(['id' => 3, 'tableId' => 1, 'title' => 'Clients', 'filter' => [], 'sort' => [], 'columnSettings' => [['columnId' => 2, 'order' => 0]]])];
		$this->scene->read = ['table:9' => false];
		// The pinned factories stop at FilterSet; the groups it builds are only carried here.
		if (!class_exists('OCA\\Tables\\Model\\FilterGroup')) {
			eval('namespace OCA\\Tables\\Model; class FilterGroup { public static function createFromInputArray(array $data): self { return new self(); } }');
		}
	}

	/** @return void A relation in a table the user cannot open is enough to refuse a personal filter, and a fixed one still works. */
	public function testAViewInUseKeepsAFixedFilter(): void {
		$this->relate(3);
		try { $this->prepare($this->filter('@me')); $this->fail('The filter of a related view became personal'); }
		catch (ToolFailure $e) { $this->assertSame(RelationMessages::viewInUse(), $e->getMessage()); }
		foreach ([$this->filter('bob'), ['title' => 'New name']] as $patch) {
			$plan = $this->prepare($patch);
			$this->assertFalse($plan['shared']);
			$this->assertArrayNotHasKey('relationUse', $plan, 'nothing else reads the columns of every table');
		}
	}

	/** @return void Other views, other targets and other types do not count as a use, and Tables before 2.2 has no relations. */
	public function testOnlyARelationToTheViewCounts(): void {
		$use = new ViewRelationUse($this->scene->services);
		$this->assertSame(ViewRelationUse::UNUSED, $use->of(3, 'alice'));
		foreach ([['targetId' => 4], ['relationType' => 'table']] as $settings) {
			$this->relate(3, $settings);
			$this->assertSame(ViewRelationUse::UNUSED, $use->of(3, 'alice'));
		}
		$this->relate(3);
		$this->assertSame(ViewRelationUse::USED, $use->of(3, 'alice'));
		$this->scene->entities['column'][90]->data['type'] = 'text';
		$this->assertSame(ViewRelationUse::UNUSED, $use->of(3, 'alice'));
		$old = $this->createMock(SchemaServices::class);
		$old->method('version')->willReturn('1.0.10');
		$old->expects($this->never())->method('get');
		$this->assertSame(ViewRelationUse::UNUSED, (new ViewRelationUse($old))->of(3, 'alice'));
	}

	/** @return void Every table counts, however many there are. */
	public function testTheTablesAreReadInParts(): void {
		for ($id = 100; $id < 1200; $id++) $this->scene->entities['table'][$id] = new SchemaNativeEntity(['id' => $id, 'title' => 'T', 'ownership' => 'bob']);
		$this->relate(3);
		$this->scene->entities['column'][90]->data['tableId'] = 1199;
		$this->assertSame(ViewRelationUse::USED, (new ViewRelationUse($this->scene->services))->of(3, 'alice'));
	}

	/** @return void When the relations cannot be read the plan says what may happen and asks for the separate confirmation. */
	public function testAnUnknownUseNeedsTheSharedConfirmation(): void {
		$this->scene->columnsReadable = false;
		$plan = $this->prepare($this->filter('@me'));
		$this->assertTrue($plan['shared']);
		$this->assertContains(RelationMessages::viewUseUnknown(), $plan['notes']);
		$this->assertStringStartsWith(RelationMessages::viewUseUnknown(), $plan['sharedMessage']);
		$this->scene->entities['table'][1]->data['ownership'] = 'bob';
		$this->assertStringStartsWith(SchemaMessages::shared(), $this->prepare($this->filter('@me'))['sharedMessage']);
		$this->scene->columnsReadable = true;
		$this->scene->entities['table'][1]->data['ownership'] = 'alice';
		$this->assertFalse($this->prepare($this->filter('@me'))['shared']);
	}

	/** @return void A relation created after the plan refuses the confirmation: it reads the relations again, once, and nothing is written. */
	public function testTheConfirmationReadsTheRelationsAgain(): void {
		$this->assertSame(ViewRelationUse::UNUSED, $this->prepare($this->filter('@me'))['relationUse']);
		$this->assertSame(1, $this->scene->columnScans);
		$this->relate(3);
		$this->expectExceptionMessage(RelationMessages::viewInUse());
		$this->prepare($this->filter('@me'));
	}

	/** @return void A personal filter that is already saved is sent again, so it is checked like a new one. */
	public function testASavedPersonalFilterIsCheckedToo(): void {
		$this->scene->entities['view'][3]->data['filter'] = [[['columnId' => 2, 'operator' => 'contains', 'value' => '@me']]];
		$same = $this->prepare($this->filter('@me'));
		$this->assertSame([ViewRelationUse::UNUSED, $same['preserved']['filter']], [$same['relationUse'], $same['changes']['filter']]);
		$this->relate(3);
		$this->assertArrayNotHasKey('relationUse', $this->prepare(['title' => 'New name']), 'a title does not send the filter');
		$this->expectExceptionMessage(RelationMessages::viewInUse());
		$this->prepare($this->filter('@me'));
	}

	/** @return void A column that cannot be read leaves the answer open, unless another relation settles it; only relations have their settings read. */
	public function testAColumnThatCannotBeReadIsUnknown(): void {
		$use = new ViewRelationUse($this->scene->services);
		$broken = static fn (string $type): object => new class($type) {
			public function __construct(private string $type) {}
			public function getTableId(): int { return 9; }
			public function getType(): string { return $this->type === '' ? throw new \TypeError('type') : $this->type; }
			public function getCustomSettingsArray(): array { throw new \TypeError('settings'); }
			public function jsonSerialize(): array { throw new \TypeError('all fields'); }
		};
		$this->scene->entities['column'] = [80 => $broken('text')] + $this->scene->entities['column'];
		$this->assertSame(ViewRelationUse::UNUSED, $use->of(3, 'alice'));
		foreach (['relation', ''] as $type) {
			unset($this->scene->entities['column'][90]);
			$this->scene->entities['column'][80] = $broken($type);
			$this->assertSame(ViewRelationUse::UNKNOWN, $use->of(3, 'alice'));
			$this->relate(3);
			$this->assertSame(ViewRelationUse::USED, $use->of(3, 'alice'));
		}
		$services = $this->createMock(SchemaServices::class);
		$services->method('version')->willThrowException(new \Error('gone'));
		$this->assertSame(ViewRelationUse::UNKNOWN, (new ViewRelationUse($services))->of(3, 'alice'));
	}

	/** @return void Past the limits the answer is open, and a relation found before them still counts. */
	public function testTheSearchIsBounded(): void {
		$answer = function (int $tables, int $columns, bool $related): string {
			$column = new SchemaNativeEntity(['id' => 1, 'type' => 'text']);
			$mapper = new class(array_fill(0, $tables, new SchemaNativeEntity(['id' => 1])), array_fill(0, $columns, $column), $related) {
				public function __construct(private array $tables, private array $columns, private bool $related) {}
				public function search(?string $term, ?string $user, int $limit): array { return array_slice($this->tables, 0, $limit); }
				public function findAllByTableIds(array $ids): array {
					$relation = new SchemaNativeEntity(['id' => 2, 'type' => 'relation', 'customSettings' => ['relationType' => 'view', 'targetId' => 3]]);
					return $this->related ? [$relation, ...$this->columns] : $this->columns;
				}
			};
			$services = $this->createMock(SchemaServices::class);
			$services->method('version')->willReturn('2.5.0');
			$services->method('get')->willReturn($mapper);
			return (new ViewRelationUse($services))->of(3, 'alice');
		};
		$this->assertSame(ViewRelationUse::UNUSED, $answer(ViewRelationUse::MAX_TABLES, 0, false));
		$this->assertSame(ViewRelationUse::UNKNOWN, $answer(ViewRelationUse::MAX_TABLES + 1, 0, false));
		$this->assertSame(ViewRelationUse::UNUSED, $answer(1, ViewRelationUse::MAX_COLUMNS, false));
		$this->assertSame(ViewRelationUse::UNKNOWN, $answer(1, ViewRelationUse::MAX_COLUMNS + 1, false));
		$this->assertSame(ViewRelationUse::USED, $answer(ViewRelationUse::MAX_TABLES + 1, ViewRelationUse::MAX_COLUMNS + 1, true));
	}

	/** @return void An answer that changes after the plan needs a new one, even when the shared confirmation was already asked for another reason. */
	public function testAnotherAnswerNeedsAnotherPlan(): void {
		$this->scene->entities['table'][1]->data['ownership'] = 'bob';
		$gateway = new class extends SchemaGateway {
			public int $writes = 0;
			public function apply(SchemaAction $action, array $prepared, string $uid): ?int { $this->writes++; return 3; }
		};
		$flow = $this->flow($gateway);
		$action = new UpdateViewAction($this->scene->preparation, new SchemaNativeWriter($this->scene->services), new SchemaObservation(new SchemaTargetReader($this->scene->services), $this->scene->gate));
		$args = ['table_id' => 1, 'view_id' => 3, 'patch' => $this->filter('@me')];
		$confirm = static fn (array $plan): array => $flow->handle($action, $args + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']], 'alice');
		$plan = $flow->preview($action, $args, 'alice');
		$this->assertTrue($plan['shared']);
		$this->assertNotContains(RelationMessages::viewUseUnknown(), $plan['notes']);
		foreach ([false, true] as $readable) {
			$this->scene->columnsReadable = $readable;
			try { $confirm($plan); $this->fail('The older confirmation was accepted'); }
			catch (PlanChanged $e) { $plan = $e->plan; }
			$this->assertSame(0, $gateway->writes);
			$this->assertSame(!$readable, in_array(RelationMessages::viewUseUnknown(), $plan['notes'], true));
		}
		$confirm($plan);
		$this->assertSame(1, $gateway->writes);
	}

	/** @param SchemaGateway $gateway Native calls. @return SchemaFlow Real confirmation protocol with the schema grant. */
	private function flow(SchemaGateway $gateway): SchemaFlow {
		$config = (new InMemoryConfig())->mock($this);
		$grants = InMemoryConfig::policy($config, new InMemoryOAuthStore());
		$grants->setGrant('alice', 'tables', 'schema', true);
		$capabilities = $this->createMock(TablesWriteCapabilities::class);
		$capabilities->method('keys')->willReturn(['tables.native_schema_api']);
		$capabilities->method('supports')->willReturn(true);
		$capabilities->method('profile')->willReturn('2.3.2');
		return new SchemaFlow($gateway, new PlanState($config), $grants, $this->createMock(TablesSessionGuard::class), $capabilities,
			new CapabilityRegistry([$capabilities], $this->createMock(LoggerInterface::class)));
	}

	/** @param int $view Target. @param array<string,mixed> $settings Other settings. @return void A relation column in bob's table. */
	private function relate(int $view, array $settings = []): void {
		$this->scene->entities['column'][90] = new SchemaNativeEntity(['id' => 90, 'tableId' => 9, 'title' => 'Client', 'type' => 'relation', 'subtype' => '',
			'customSettings' => $settings + ['relationType' => 'view', 'targetId' => $view, 'labelColumn' => 2]]);
	}

	/** @param string $who Account or placeholder. @return array<string,mixed> Patch of the filter. */
	private function filter(string $who): array {
		return ['filter' => [[['column_id' => 2, 'operator' => 'contains', 'value' => $who]]]];
	}

	/** @param array<string,mixed> $patch Requested change. @return array<string,mixed> Prepared intent of view 3. */
	private function prepare(array $patch): array {
		return $this->scene->prepare('update_view', ['table_id' => 1, 'view_id' => 3, 'patch' => $patch], 'alice', '2.3.2');
	}
}
