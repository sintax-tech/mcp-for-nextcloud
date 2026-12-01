<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Tables\Checking\{TableParents, TableReferences};
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use PHPUnit\Framework\TestCase;

/** Views/columns/rows inherit the actual table, not a caller-supplied parent. */
final class TableReferencesTest extends TestCase {
	public function testEveryChildUsesItsActualTable(): void {
		$refs = TableScopeScene::references(TableScopeScene::scope($this, ['1']), ['view:21' => 1, 'view:22' => 3, 'column:11' => 1, 'row:8' => 3]);
		$this->assertTrue($refs->allows('alice', 'table', 1));
		$this->assertTrue($refs->allows('alice', 'view', 21));
		$this->assertTrue($refs->allows('alice', 'column', 11));
		foreach ([['view', 22], ['row', 8], ['view', 999], ['other', 1]] as [$kind, $id]) $this->assertFalse($refs->allows('alice', $kind, $id));
	}
	public function testUnreadableAndUnrestrictedNeverResolveAnyParent(): void {
		$parents = $this->createMock(TableParents::class);
		$parents->expects($this->never())->method('tableOf');
		$this->assertTrue((new TableReferences(TableScopeScene::scope($this, null), $parents))->allows('alice', 'view', 21));
		$this->expectException(PolicyUnavailable::class);
		(new TableReferences(TableScopeScene::scope($this, new PolicyUnavailable('unreadable')), $parents))->require('alice', 'view', 21);
	}
	public function testRelationsCheckSourceAndDestinationAndKeepNoHiddenIdentifiers(): void {
		$refs = TableScopeScene::references(TableScopeScene::scope($this, ['1']), ['view:22' => 3]);
		$ordinary = ['id' => 11, 'tableId' => 1, 'type' => 'text'];
		$relation = ['id' => 12, 'tableId' => 1, 'type' => 'relation', 'customSettings' => ['relationType' => 'view', 'targetId' => 22, 'labelColumn' => 31]];
		$this->assertTrue($refs->allowsColumn('alice', $ordinary));
		$this->assertFalse($refs->allowsColumn('alice', $relation));
		$this->assertFalse($refs->allowsColumn('alice', array_replace($ordinary, ['tableId' => 3])));
		$this->expectException(ToolFailure::class);
		$refs->requireColumn('alice', $relation);
	}
	public function testRelationLabelMustBelongToItsAdmittedDestinationToo(): void {
		$refs = TableScopeScene::references(TableScopeScene::scope($this, ['1', '2']), ['column:21' => 2, 'column:31' => 3, 'column:11' => 1]);
		$relation = ['tableId' => 1, 'type' => 'relation', 'customSettings' => ['relationType' => 'table', 'targetId' => 2, 'labelColumn' => 21]];
		$this->assertTrue($refs->allowsColumn('alice', $relation));
		$relation['customSettings']['labelColumn'] = 31;
		$this->assertFalse($refs->allowsColumn('alice', $relation), 'Never publish a label column from an excluded table');
		$relation['customSettings']['labelColumn'] = 11;
		$this->assertFalse($refs->allowsColumn('alice', $relation), 'A label from a different selected table is not the relation destination');
		unset($relation['customSettings']['labelColumn']);
		$this->assertFalse($refs->allowsColumn('alice', $relation));
	}

	public function testMalformedOrMissingRelationOriginNeverWidensARestriction(): void {
		$refs = TableScopeScene::references(TableScopeScene::scope($this, ['1']));
		foreach ([[], ['relationType' => 'table', 'targetId' => '01'], ['relationType' => 'table', 'targetId' => 0], ['relationType' => 'view', 'targetId' => 999]] as $settings) {
			$this->assertFalse($refs->allowsColumn('alice', ['tableId' => 1, 'type' => 'relation', 'customSettings' => $settings]));
		}
	}
}
