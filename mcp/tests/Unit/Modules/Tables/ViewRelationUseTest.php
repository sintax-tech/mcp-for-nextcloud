<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Integration\{SchemaNativeWriter, SchemaObservation, SchemaServices, UpdateViewAction, ViewRelationUse};
use OCA\Mcp\Modules\Tables\Presentation\{RelationMessages, SchemaMessages};
use OCA\Mcp\Modules\Tables\Writing\SchemaTargetChanged;
use PHPUnit\Framework\TestCase;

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

	/** @return void A relation created after the last preparation stops the native call. */
	public function testARelationCreatedBeforeTheWriteStopsIt(): void {
		$writer = $this->createMock(SchemaNativeWriter::class);
		$writer->expects($this->once())->method('updateView')->willReturn(3);
		$action = new UpdateViewAction($this->scene->preparation, $writer, $this->createMock(SchemaObservation::class));
		$plan = $this->prepare($this->filter('@me'));
		$this->assertSame(3, $action->apply($plan, 'alice'));
		$this->relate(3);
		$this->expectException(SchemaTargetChanged::class);
		$action->apply($plan, 'alice');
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
