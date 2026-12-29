<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState, PlanText};
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Tables\Checking\{TableScope, TableScopeRefusal};
use OCA\Mcp\Modules\Tables\Integration\{CreateColumnAction, SchemaAction, SchemaGateway, SchemaNativeWriter, SchemaObservation, SchemaTargetReader, ScopedSchemaGateway, ScopedSchemaTargetReader, TableMetadataServices, TableQueryScope, TablesWriteCapabilities, UpdateColumnAction};
use OCA\Mcp\Modules\Tables\Presentation\{RelationMessages, SchemaMessages, SchemaPlanRenderer};
use OCA\Mcp\Modules\Tables\{TablesModule, TablesSessionGuard};
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use Psr\Container\ContainerInterface;
use OCA\Mcp\Modules\Tables\Tools\{CreateColumn, ListRelationTargets, UpdateColumn};
use OCA\Mcp\Modules\Tables\Writing\SchemaFlow;
use OCA\Mcp\Tests\Integration\Compat\LegacyCatalogContract;
use OCA\Mcp\Tests\Unit\Contract\Oracle\GoldenFile;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** Relation columns and technical names, from the request to the native call: who may use the target, who sees it and what is refused. */
final class RelationColumnTest extends TestCase {
	/** A new relation of table 1 to table 5, labelled by its name. */
	private const CREATE = ['table_id' => 1, 'title' => 'Client', 'type' => 'relation', 'subtype' => '', 'relation' => ['target_type' => 'table', 'target_id' => 5, 'label_column_id' => 51]];

	private SchemaPreparationScene $scene;

	/** @return void Table 1 is alice's alone; table 5 and its view 6 are bob's, and alice reads them. */
	protected function setUp(): void {
		$this->scene = new SchemaPreparationScene($this);
		$this->scene->shares = [];
		$this->scene->entities['table'] = [1 => new SchemaNativeEntity(['id' => 1, 'title' => 'Orders', 'ownership' => 'alice']),
			5 => new SchemaNativeEntity(['id' => 5, 'title' => "Clients\u{202E}", 'ownership' => 'bob'])];
		$this->scene->entities['view'] = [6 => new SchemaNativeEntity(['id' => 6, 'tableId' => 5, 'title' => 'Active clients', 'columnSettings' => [['columnId' => 51]]])];
		$this->scene->entities['column'] = [2 => new SchemaNativeEntity(['id' => 2, 'tableId' => 1, 'title' => 'Number', 'type' => 'text', 'subtype' => 'line', 'technicalName' => 'order_number'])];
		foreach ([51 => ['Name', 'text', 'line'], 52 => ['Code', 'number', ''], 53 => ['Kind', 'selection', ''], 54 => ['Notes', 'text', 'long'], 55 => ['Score', 'number', 'stars']] as $id => [$title, $type, $subtype]) {
			$this->scene->entities['column'][$id] = new SchemaNativeEntity(['id' => $id, 'tableId' => 5, 'title' => $title, 'type' => $type, 'subtype' => $subtype]);
		}
	}

	/** @return void Tables receives exactly the settings its own screen sends, the plan names the target, and the receipt reads them back. */
	public function testARelationIsPlannedAndCreated(): void {
		$native = $this->recorder();
		$flow = $this->flow();
		$plan = $flow->preview($this->action(true), self::CREATE + ['technical_name' => 'client'], 'alice');
		$this->assertSame([], $native->calls);
		$this->assertSame(['type' => 'table', 'id' => 5, 'title' => "Clients\u{FFFD}"], $plan['relation']['target']);
		$this->assertSame(['id' => 51, 'title' => 'Name'], $plan['relation']['label']);
		$this->assertSame(['relation', 'table', 5, 51, 'client'], [$plan['after']['type'], $plan['after']['relationType'], $plan['after']['targetId'], $plan['after']['labelColumn'], $plan['after']['technicalName']]);
		$this->assertFalse($plan['shared']);
		$this->assertStringStartsWith("- Related table: Clients\u{FFFD} (ID 5)\n- Label of the related rows: column Name (ID 51)\n\n> {", SchemaPlanRenderer::render($plan));
		$card = explode("\n", PlanText::forCard(static fn (): string => SchemaPlanRenderer::render($plan)));
		$this->assertStringContainsString(PlanText::ITEM, $card[0]);
		$this->assertStringContainsString(PlanText::INEXACT, $card[0], 'a marked name is not approved from the card');
		$this->assertStringNotContainsString(PlanText::INEXACT, $card[1]);
		$receipt = $this->answer($flow, true, self::CREATE + ['technical_name' => 'client'], $plan);
		$this->assertSame(['observed', []], [$receipt['status'], $receipt['differentFields']]);
		$this->assertSame([['relationType' => 'table', 'targetId' => 5, 'labelColumn' => 51]], array_column($native->calls, 'customSettings'));
		$this->assertSame(['client'], array_column($native->calls, 'technicalName'));
		GoldenFile::assertMatches($this, __DIR__ . '/../../Contract/effects/tables.create-relation-column.json',
			['tool' => 'tables_create_column', 'plan' => array_diff_key($plan, ['plan_state' => true]), 'nativeCalls' => $native->calls, 'receipt' => $receipt]);
	}

	/** @return void A missing target, an unreadable one, a foreign label and a label the screen does not offer end in one refusal that names nothing. */
	public function testEveryUnusableTargetHasTheSameRefusal(): void {
		$cases = ['missing table' => [['target_id' => 99], null], 'missing view' => [['target_type' => 'view', 'target_id' => 99], null],
			'unreadable table' => [[], 'table:5'], 'unreadable view' => [['target_type' => 'view', 'target_id' => 6], 'view:6'],
			'label of the source' => [['label_column_id' => 2], null], 'missing label' => [['label_column_id' => 99], null],
			'label the view hides' => [['target_type' => 'view', 'target_id' => 6, 'label_column_id' => 52], null],
			'selection' => [['label_column_id' => 53], null], 'long text' => [['label_column_id' => 54], null], 'stars' => [['label_column_id' => 55], null]];
		foreach ($cases as $case => [$relation, $unreadable]) {
			$this->scene->read = $unreadable === null ? [] : [$unreadable => false];
			$args = array_replace_recursive(self::CREATE, ['relation' => $relation]);
			$this->assertSame(RelationMessages::refused(), $this->refusal(fn () => $this->flow()->preview($this->action(true), $args, 'alice')), $case);
		}
		$this->scene->read = [];
		foreach ([['target_type' => 'table', 'target_id' => 5, 'label_column_id' => 52], ['target_type' => 'view', 'target_id' => 6, 'label_column_id' => 51]] as $relation) {
			$this->assertTrue($this->flow()->preview($this->action(true), ['relation' => $relation] + self::CREATE, 'alice')['requiresConfirmation']);
		}
	}

	/** @return void Access lost after the plan refuses the write, and a renamed target or label asks again. */
	public function testTheTargetIsCheckedAgainWhenWriting(): void {
		$native = $this->recorder();
		$flow = $this->flow();
		$plan = $flow->preview($this->action(true), self::CREATE, 'alice');
		$this->scene->read = ['table:5' => false];
		$this->assertSame(RelationMessages::refused(), $this->refusal(fn () => $this->answer($flow, true, self::CREATE, $plan)));
		$this->scene->read = [];
		foreach ([['table', 5], ['column', 51]] as [$kind, $id]) {
			$title = $this->scene->entities[$kind][$id]->data['title'];
			$this->scene->entities[$kind][$id]->data['title'] = 'Suppliers';
			try { $this->answer($flow, true, self::CREATE, $plan); $this->fail('A renamed ' . $kind . ' kept the approval'); }
			catch (PlanChanged) { $this->scene->entities[$kind][$id]->data['title'] = $title; }
		}
		$this->assertSame([], $native->calls);
	}

	/** @return void Anybody else who may open the table sees the labels: the plan says so and nothing is written without the separate confirmation. */
	public function testLabelsShownToOthersNeedTheSharedConfirmation(): void {
		$native = $this->recorder();
		$cases = ['share' => fn () => $this->scene->shares = [['id' => 9]], 'application' => fn () => $this->scene->applications = [3],
			'owner' => fn () => $this->scene->entities['table'][1]->data['ownership'] = 'carol'];
		foreach ($cases as $case => $arrange) {
			$this->scene->shares = $this->scene->applications = [];
			$arrange();
			$flow = $this->flow();
			$plan = $flow->preview($this->action(true), self::CREATE, 'alice');
			$this->assertTrue($plan['shared'], $case);
			$this->assertContains(RelationMessages::disclosure(), $plan['notes'], $case);
			$asked = $this->answer($flow, true, self::CREATE, $plan);
			$this->assertStringContainsString(RelationMessages::disclosure(), $asked['message'], $case);
			$this->assertSame($case === 'owner', str_contains($asked['message'], SchemaMessages::shared()), $case);
			$this->assertSame([], $native->calls, $case);
		}
		$this->assertSame('observed', $this->answer($flow, true, self::CREATE + ['confirm_shared' => true], $plan)['status']);
		$this->assertCount(1, $native->calls);
	}

	/** @return void Where Tables does not check the target, the type is refused with the reason and other columns still work. */
	public function testAVersionWithoutTheNativeCheckRefusesTheTypeOnly(): void {
		$this->scene->relations = false;
		$this->scene->entities['column'][3] = $this->relationColumn();
		$this->assertSame(RelationMessages::unsupported(), $this->refusal(fn () => $this->flow()->preview($this->action(true), self::CREATE, 'alice')));
		$this->assertSame(RelationMessages::unsupported(), $this->refusal(fn () => $this->flow()->preview($this->action(false), ['table_id' => 1, 'column_id' => 3, 'patch' => ['title' => 'New']], 'alice')));
		$this->assertArrayNotHasKey('relation', $this->flow()->preview($this->action(true), ['table_id' => 1, 'title' => 'New', 'type' => 'text', 'subtype' => 'line', 'technical_name' => 'new'], 'alice'));
	}

	/** @return void An existing relation keeps its target and its width; only the label changes, and a new title discloses nothing new. */
	public function testAnExistingRelationKeepsItsTarget(): void {
		$native = $this->recorder();
		$this->scene->shares = [['id' => 9]];
		$this->scene->entities['column'][3] = $this->relationColumn();
		$flow = $this->flow();
		$rename = ['table_id' => 1, 'column_id' => 3, 'patch' => ['title' => 'Buyer']];
		$plan = $flow->preview($this->action(false), $rename, 'alice');
		$this->assertSame([false, false], [$plan['shared'], isset($plan['relation'])]);
		$this->assertSame([5, 5], [$plan['before']['targetId'], $plan['after']['targetId']]);
		$this->assertSame('observed', $this->answer($flow, false, $rename, $plan)['status']);
		$label = ['table_id' => 1, 'column_id' => 3, 'patch' => ['relation_label_column_id' => 52]];
		$plan = $flow->preview($this->action(false), $label, 'alice');
		$this->assertSame([true, 51, 52, 'Code'], [$plan['shared'], $plan['before']['labelColumn'], $plan['after']['labelColumn'], $plan['relation']['label']['title']]);
		$receipt = $this->answer($flow, false, $label + ['confirm_shared' => true], $plan);
		$this->assertSame('observed', $receipt['status']);
		GoldenFile::assertMatches($this, __DIR__ . '/../../Contract/effects/tables.update-relation-label.json',
			['tool' => 'tables_update_column', 'plan' => array_diff_key($plan, ['plan_state' => true]), 'nativeCalls' => array_slice($native->calls, -1), 'receipt' => $receipt]);
		$settings = array_column($native->calls, 'customSettings');
		$this->assertSame([[5, 51, 300], [5, 52, 300]], array_map(static fn (array $s): array => [$s['targetId'], $s['labelColumn'], $s['width']], $settings));
		$this->assertArrayNotHasKey('targetSetBy', $settings[1], 'the author is written by Tables only');
		foreach ([['relation_label_column_id' => 53], ['relation_label_column_id' => 2]] as $patch) {
			$this->assertSame(RelationMessages::refused(), $this->refusal(fn () => $flow->preview($this->action(false), ['patch' => $patch] + $label, 'alice')));
		}
	}

	/** @return void Tables resolves the filter of the related view as the reader, so a view that changes with the person is refused for a new relation and for a new label. */
	public function testAViewWhoseFilterDependsOnTheReaderIsRefused(): void {
		$rule = static fn (mixed $value): array => [[['columnId' => 51, 'operator' => 'is-equal', 'value' => $value]]];
		$create = array_replace_recursive(self::CREATE, ['relation' => ['target_type' => 'view', 'target_id' => 6]]);
		$this->scene->entities['column'][3] = $this->relationColumn(['relationType' => 'view', 'targetId' => 6, 'labelColumn' => 51]);
		$relabel = ['table_id' => 1, 'column_id' => 3, 'patch' => ['relation_label_column_id' => 51]];
		foreach (['@me', '@my-name', '@anything-new', '@@me'] as $value) {
			$this->scene->entities['view'][6]->data['filter'] = $rule($value);
			foreach ([[true, $create], [false, $relabel]] as [$new, $args]) {
				$this->assertSame(RelationMessages::personalFilter(), $this->refusal(fn () => $this->flow()->preview($this->action($new), $args, 'alice')), $value);
			}
		}
		$this->assertTrue($this->flow()->preview($this->action(false), ['patch' => ['title' => 'Buyer']] + $relabel, 'alice')['requiresConfirmation'], 'a new title discloses nothing');
		foreach (['Curitiba', '@checked', '@datetime-days-ago:7', '@selection-id-4', '@relation-id-9', 'me@example.org', 5] as $value) {
			$this->scene->entities['view'][6]->data['filter'] = $rule($value);
			$this->assertSame('view', $this->flow()->preview($this->action(true), $create, 'alice')['relation']['target']['type'], (string)$value);
		}
	}

	/** @return void The type and the default of a column used by the filter change what the view shows, so they ask for a new plan. */
	public function testAChangedFilterColumnNeedsAnotherPlan(): void {
		$native = $this->recorder();
		$this->scene->entities['view'][6]->data['filter'] = [[['columnId' => 52, 'operator' => 'is-equal', 'value' => '7']]];
		$create = array_replace_recursive(self::CREATE, ['relation' => ['target_type' => 'view', 'target_id' => 6]]);
		$flow = $this->flow();
		foreach (['numberDefault' => 7, 'type' => 'text'] as $field => $value) {
			$plan = $flow->preview($this->action(true), $create, 'alice');
			$this->scene->entities['column'][52]->data[$field] = $value;
			try { $this->answer($flow, true, $create, $plan); $this->fail('The approval survived a new ' . $field); }
			catch (PlanChanged) { $this->assertSame([], $native->calls, $field); }
		}
	}

	/** @return void Without access to the target, or once the view hides the label, a rename says that a relation exists and shows none of its IDs. */
	public function testARenameHidesTheTargetTheUserCannotRead(): void {
		$native = $this->recorder();
		$rename = ['table_id' => 1, 'column_id' => 3, 'patch' => ['title' => 'Buyer']];
		$ids = ['relationType' => 1, 'targetId' => 1, 'labelColumn' => 1];
		foreach (['table without access' => ['table', 5, 51], 'label the view hides' => ['view', 6, 52]] as $case => [$type, $target, $label]) {
			$this->scene->entities['column'][3] = $this->relationColumn(['relationType' => $type, 'targetId' => $target, 'labelColumn' => $label]);
			$this->scene->read = $type === 'table' ? ['table:5' => false] : [];
			$flow = $this->flow();
			$plan = $flow->preview($this->action(false), $rename, 'alice');
			$receipt = $this->answer($flow, false, $rename, $plan);
			$this->assertSame('observed', $receipt['status'], $case);
			foreach ([$plan['before'], $plan['after'], $receipt['observed']] as $shown) {
				$this->assertSame('relation', $shown['type'], $case);
				$this->assertSame([], array_intersect_key($shown, $ids), $case);
			}
			$this->assertContains(RelationMessages::hidden(), $plan['notes'], $case);
			$kept = $native->calls[array_key_last($native->calls)]['customSettings'];
			$this->assertSame([$target, $label], [$kept['targetId'], $kept['labelColumn']], 'the relation itself stays');
		}
		$relabel = $this->flow()->preview($this->action(false), ['patch' => ['relation_label_column_id' => 51]] + $rename, 'alice');
		$this->assertSame([[], 51], [array_intersect_key($relabel['before'], $ids), $relabel['after']['labelColumn']], 'the readable label is shown, the hidden one is not');
	}

	/** @return void A relation changed in Tables between the check and the write is never put back: the new state needs its own plan. */
	public function testAChangeRightBeforeTheWriteIsNotUndone(): void {
		$native = $this->recorder();
		$this->scene->entities['column'][3] = $this->relationColumn();
		$changed = $this->relationColumn(['relationType' => 'view', 'targetId' => 6, 'labelColumn' => 51]);
		$rename = ['table_id' => 1, 'column_id' => 3, 'patch' => ['title' => 'Buyer']];
		$plan = $this->flow()->preview($this->action(false), $rename, 'alice');
		$racing = $this->flow(function () use ($changed): void { $this->scene->entities['column'][3] = $changed; });
		try { $this->answer($racing, false, $rename, $plan); $this->fail('The older target was written back'); }
		catch (PlanChanged $e) { $this->assertSame(['view', 6], [$e->plan['before']['relationType'], $e->plan['before']['targetId']]); }
		$this->assertSame([], $native->calls);
		$gone = $this->flow(function (): void { unset($this->scene->entities['column'][3]); });
		$plan = $gone->preview($this->action(false), $rename, 'alice');
		$this->assertSame(CommonMessages::notFound(), $this->refusal(fn () => $this->answer($gone, false, $rename, $plan)), 'a column that is gone is a refusal, not an uncertain write');
		$this->assertSame([], $native->calls);
	}

	/** @return void A target changed after the last read of the column survives a rename, and the receipt says which one is there now. */
	public function testAChangeDuringTheNativeWriteSurvivesARename(): void {
		$native = $this->recorder();
		$rename = ['table_id' => 1, 'column_id' => 3, 'patch' => ['title' => 'Buyer', 'technical_name' => 'buyer']];
		$other = ['relationType' => 'view', 'targetId' => 6, 'labelColumn' => 51];
		foreach (['race' => 'before the update of Tables', 'later' => 'before the receipt'] as $moment => $case) {
			$this->scene->entities['column'][3] = $this->relationColumn();
			$plan = $this->flow()->preview($this->action(false), $rename, 'alice');
			$native->race = $native->later = null;
			$native->$moment = function () use ($other): void {
				$column = $this->scene->entities['column'][3];
				$column->data['customSettings'] = $other + $column->data['customSettings'];
			};
			$receipt = $this->answer($this->flow(), false, $rename, $plan);
			$stored = $this->scene->entities['column'][3]->data;
			$this->assertSame(['Buyer', 'buyer', 6], [$stored['title'], $stored['technicalName'], $stored['customSettings']['targetId']], $case);
			$this->assertSame(['different', RelationMessages::changedMeanwhile()], [$receipt['status'], $receipt['message']], $case);
			$this->assertContains('relation', $receipt['differentFields'], $case);
			$this->assertSame($other, array_intersect_key($receipt['observed'], $other), $case);
			$this->assertArrayNotHasKey('relationChanged', $receipt['observed'], $case);
		}
	}

	/** @return void Settings stored with other spacing and order keep their text in a rename, and a target changed meanwhile keeps its own. */
	public function testSettingsOfAnOlderVersionAreNotWrittenAgain(): void {
		$native = $this->recorder();
		$rename = ['table_id' => 1, 'column_id' => 3, 'patch' => ['title' => 'Buyer']];
		$old = '{ "targetSetBy": "alice", "width": 300, "labelColumn": 51, "targetId": 5, "relationType": "table" }';
		$other = '{ "relationType": "view", "targetId": 6, "labelColumn": 51 }';
		foreach (['quiet' => [null, $old, 'observed'], 'changed meanwhile' => [$other, $other, 'different']] as $case => [$race, $kept, $status]) {
			$this->scene->entities['column'][3] = $this->relationColumn();
			$this->scene->entities['column'][3]->setCustomSettings($old);
			$plan = $this->flow()->preview($this->action(false), $rename, 'alice');
			$native->race = $race === null ? null : fn () => $this->scene->entities['column'][3]->setCustomSettings($race);
			$this->assertSame($status, $this->answer($this->flow(), false, $rename, $plan)['status'], $case);
			$stored = $this->scene->entities['column'][3];
			$this->assertSame(['Buyer', $kept], [$stored->getTitle(), $stored->getCustomSettings()], $case);
		}
	}

	/** @return void An author that no Tables version writes today, or none, does not make a rename write the settings either. */
	public function testAnOddAuthorIsNotWrittenAgain(): void {
		$native = $this->recorder();
		$rename = ['table_id' => 1, 'column_id' => 3, 'patch' => ['title' => 'Buyer']];
		$other = '{ "relationType": "view", "targetId": 6, "labelColumn": 51 }';
		$target = ['relationType' => 'table', 'targetId' => 5, 'labelColumn' => 51];
		foreach (['""' => null, 'null' => null, '7' => '7', '1.5' => '1.5', '0' => '0', 'true' => '1', 'false' => null, '["alice"]' => null, '"alice"' => 'alice'] as $author => $sent) {
			$old = '{ "targetSetBy": ' . $author . ', "relationType": "table", "targetId": 5, "labelColumn": 51 }';
			foreach ([null, $other] as $race) {
				$case = $author . ($race === null ? ' quiet' : ' changed meanwhile');
				$this->scene->entities['column'][3] = $this->relationColumn();
				$this->scene->entities['column'][3]->setCustomSettings($old);
				$plan = $this->flow()->preview($this->action(false), $rename, 'alice');
				$native->race = $race === null ? null : fn () => $this->scene->entities['column'][3]->setCustomSettings($race);
				$native->calls = [];
				$this->assertSame($race === null ? 'observed' : 'different', $this->answer($this->flow(), false, $rename, $plan)['status'], $case);
				$stored = $this->scene->entities['column'][3];
				$this->assertSame(['Buyer', $race ?? $old], [$stored->getTitle(), $stored->getCustomSettings()], $case);
				$this->assertSame($target + ($sent === null ? [] : ['targetSetBy' => $sent]), $native->calls[0]['customSettings'], $case);
			}
		}
	}

	/** @return void A target outside the scope of the account, put there during a rename, is a difference like any other and stays unnamed. */
	public function testATargetThatLeavesTheScopeDuringARenameIsADifference(): void {
		$native = $this->recorder();
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('scopeItems')->willReturn(['1', '5']);
		$this->scene->scoped = TableScopeScene::references(new TableScope($policy), ['column:3' => 1, 'column:51' => 5, 'column:71' => 7]);
		$this->scene->entities['table'][7] = new SchemaNativeEntity(['id' => 7, 'title' => 'Salaries', 'ownership' => 'bob']);
		$this->scene->entities['column'][71] = new SchemaNativeEntity(['id' => 71, 'tableId' => 7, 'title' => 'Person', 'type' => 'text', 'subtype' => 'line']);
		$this->scene->entities['column'][3] = $this->relationColumn();
		$rename = ['table_id' => 1, 'column_id' => 3, 'patch' => ['title' => 'Buyer']];
		$plan = $this->flow()->preview($this->action(false), $rename, 'alice');
		$native->race = function (): void { $this->scene->entities['column'][3]->data['customSettings'] = ['relationType' => 'table', 'targetId' => 7, 'labelColumn' => 71]; };
		$receipt = $this->answer($this->flow(), false, $rename, $plan);
		$this->assertSame(['different', ['relation'], RelationMessages::changedMeanwhile()], [$receipt['status'], $receipt['differentFields'], $receipt['message']]);
		$this->assertSame('Buyer', $receipt['observed']['title']);
		$this->assertSame([], array_intersect_key($receipt['observed'], ['relationType' => 1, 'targetId' => 1, 'labelColumn' => 1]));
		$this->assertStringNotContainsString('Salaries', json_encode($receipt, JSON_THROW_ON_ERROR));
		$this->assertSame(7, $this->scene->entities['column'][3]->data['customSettings']['targetId']);
	}

	/** @return void The receipt shows the relation it read only when the user reads that one, whatever the plan could show. */
	public function testTheReceiptChecksTheRelationItRead(): void {
		$native = $this->recorder();
		$rename = ['table_id' => 1, 'column_id' => 3, 'patch' => ['title' => 'Buyer']];
		$ids = ['relationType' => 1, 'targetId' => 1, 'labelColumn' => 1];
		$this->scene->entities['table'][7] = new SchemaNativeEntity(['id' => 7, 'title' => 'Salaries', 'ownership' => 'bob']);
		$this->scene->entities['column'][71] = new SchemaNativeEntity(['id' => 71, 'tableId' => 7, 'title' => 'Person', 'type' => 'text', 'subtype' => 'line']);
		$cases = ['another target' => ['different', ['relation'], function (): void {
			$this->scene->read = ['table:7' => false];
			$this->scene->entities['column'][3]->data['customSettings'] = ['relationType' => 'table', 'targetId' => 7, 'labelColumn' => 71];
		}], 'access lost' => ['observed', [], function (): void { $this->scene->read = ['table:5' => false]; }]];
		foreach ($cases as $case => [$status, $fields, $later]) {
			$this->scene->read = [];
			$this->scene->entities['column'][3] = $this->relationColumn();
			$plan = $this->flow()->preview($this->action(false), $rename, 'alice');
			$this->assertSame(5, $plan['after']['targetId'], $case);
			$native->later = $later;
			$receipt = $this->answer($this->flow(), false, $rename, $plan);
			$this->assertSame([$status, $fields], [$receipt['status'], $receipt['differentFields']], $case);
			$this->assertSame([], array_intersect_key($receipt['observed'], $ids), $case);
			$this->assertSame('relation', $receipt['observed']['type'], $case);
		}
	}

	/** @return void A target outside the scope of the account gets one refusal, whether the relation is new or already there. */
	public function testTheScopeRefusalIsTheSameForANewAndAnExistingRelation(): void {
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('scopeItems')->willReturn(['1']);
		$scope = new TableScope($policy);
		$references = TableScopeScene::references($scope, ['column:3' => 1, 'column:51' => 5]);
		$this->scene->entities['column'][3] = $this->relationColumn();
		$reader = new ScopedSchemaTargetReader(new SchemaTargetReader($this->scene->services), $references, new TableQueryScope($references, $this->createMock(TableMetadataServices::class)));
		try { $reader->target('column', 3, 'alice', 1); $this->fail('The excluded relation was opened'); }
		catch (TableScopeRefusal $e) { $this->assertSame(RelationMessages::refused(), $e->getMessage()); }
		$this->scene->scoped = $references;
		$this->assertSame(RelationMessages::refused(), $this->refusal(fn () => $this->flow()->preview($this->action(true), self::CREATE, 'alice')));
	}

	/** @return void An installation without the native check, or without technical names, does not offer the fields it would refuse. */
	public function testOnlySupportedFieldsArePublished(): void {
		foreach ([['2.4.0', true, true, true], ['2.3.2', false, false, true], ['1.0.10', false, false, false], [null, true, false, false]] as [$profile, $supports, $relation, $name]) {
			$capabilities = $this->createMock(TablesWriteCapabilities::class);
			$capabilities->method('supports')->willReturn($supports);
			$profile === null ? $capabilities->method('profile')->willThrowException(new \RuntimeException()) : $capabilities->method('profile')->willReturn($profile);
			$tools = array_column((new TablesModule($this->createMock(ContainerInterface::class), $capabilities))->definitions(), 'inputSchema', 'name');
			$create = $tools['tables_create_column']['properties'];
			$update = $tools['tables_update_column']['properties']['patch']['properties'];
			$this->assertSame([$relation, $relation, $relation], [isset($create['relation']), in_array('relation', $create['type']['enum'], true), isset($update['relation_label_column_id'])], (string)$profile);
			$this->assertSame([$name, $name], [isset($create['technical_name']), isset($update['technical_name'])], (string)$profile);
			$this->assertSame(['text', 'number', 'selection', 'datetime', 'usergroup'], array_slice($create['type']['enum'], 0, 5));
		}
	}

	/** @return void The relation comes with its type and only with it, a target is no field of an update, and the names Tables keeps are refused. */
	public function testInvalidRequestsNeverReachTheTarget(): void {
		$create = array_diff_key(self::CREATE, ['relation' => true]);
		foreach ([$create, ['type' => 'text', 'subtype' => 'line'] + self::CREATE, ['subtype' => 'line'] + self::CREATE,
			self::CREATE + ['options' => [['name' => 'targetId', 'value' => 5]]]] as $args) $this->assertInvalid(true, $args);
		foreach (['Client', '1client', 'client name', "client\n", 'id', 'created_by', 'data', '', str_repeat('a', 201)] as $name) {
			$this->assertInvalid(true, ['technical_name' => $name] + self::CREATE);
		}
		foreach ([['relation' => self::CREATE['relation']], ['relation_label_column_id' => 51], ['technical_name' => 'last_edit_at']] as $patch) {
			$this->assertInvalid(false, ['table_id' => 1, 'column_id' => 2, 'patch' => $patch]);
		}
	}

	/** @return void A technical name is unique in the table, its change warns about integrations, and repeating the current one does not. */
	public function testTechnicalNames(): void {
		$this->assertSame(RelationMessages::nameTaken(), $this->refusal(fn () => $this->flow()->preview($this->action(true), self::CREATE + ['technical_name' => 'order_number'], 'alice')));
		$native = $this->recorder();
		$flow = $this->flow();
		$args = ['table_id' => 1, 'column_id' => 2, 'patch' => ['technical_name' => 'number']];
		$plan = $flow->preview($this->action(false), $args, 'alice');
		$this->assertSame(['order_number', 'number'], [$plan['before']['technicalName'], $plan['after']['technicalName']]);
		$this->assertContains(RelationMessages::nameChange(), $plan['notes']);
		$receipt = $this->answer($flow, false, $args, $plan);
		$this->assertSame(['observed', 'number'], [$receipt['status'], $receipt['observed']['technicalName']]);
		$this->assertSame('number', $native->calls[0]['technicalName']);
		$this->assertNotContains(RelationMessages::nameChange(), $flow->preview($this->action(false), $args, 'alice')['notes']);
		$plan = $flow->preview($this->action(false), ['table_id' => 1, 'column_id' => 2, 'patch' => ['title' => 'No name asked']], 'alice');
		$this->assertArrayNotHasKey('technicalName', $plan['after']);
		$this->assertNotContains('technicalName', $plan['rewrittenFields'], 'Tables keeps the name it has');
		$this->assertSame(SchemaMessages::incompatible(), $this->refusal(fn () => $this->scene->prepare('update_column', $args, 'alice', '1.0.10')));
	}

	/** @return void Scope taken from the target between the check and the write stops the native call with the same refusal. */
	public function testTheScopeOfTheTargetIsCheckedBeforeTheNativeCall(): void {
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('scopeItems')->willReturn(['1']);
		$scope = new TableScope($policy);
		$inner = $this->createMock(SchemaGateway::class);
		$inner->expects($this->never())->method('apply');
		$prepared = ['arguments' => ['table_id' => 1], 'relation' => ['target' => ['type' => 'table', 'id' => 2], 'label' => ['id' => 21]]];
		$this->expectException(TableScopeRefusal::class);
		$this->expectExceptionMessage(RelationMessages::refused());
		(new ScopedSchemaGateway($inner, $scope, TableScopeScene::references($scope)))->apply($this->action(true), $prepared, 'alice');
	}

	/** @return void What this version publishes is the declared addition to the released catalog. */
	public function testThePublishedAdditionIsDeclared(): void {
		$list = ListRelationTargets::definition();
		$this->assertSame([[$list->name => $list->operation], ['schema'], [TablesWriteCapabilities::RELATION]], [LegacyCatalogContract::TABLES_RELATION_TOOLS_1_8_0, $list->grantAllOf, $list->requires]);
		$create = CreateColumn::definition()->inputSchema;
		$update = UpdateColumn::definition()->inputSchema;
		foreach (LegacyCatalogContract::TABLES_COLUMN_ARGUMENTS_1_8_0 as $tool => $added) {
			$fields = $tool === 'tables_create_column' ? $create : $update['properties']['patch'];
			foreach ($added as $argument) {
				$this->assertArrayHasKey($argument, $fields['properties']);
				$this->assertNotContains($argument, $fields['required']);
			}
		}
	}

	/** @param bool $create Whether the column is new. @param array<string,mixed> $args Request. @return void */
	private function assertInvalid(bool $create, array $args): void {
		try { $this->flow()->preview($this->action($create), $args, 'alice'); }
		catch (\InvalidArgumentException) { $this->addToAssertionCount(1); return; }
		$this->fail('Accepted: ' . json_encode($args));
	}

	/** @param callable():mixed $call Refused call. @return string Its message. */
	private function refusal(callable $call): string {
		try { $call(); } catch (ToolFailure $e) { return $e->getMessage(); }
		$this->fail('Nothing was refused');
	}

	/** @param array<string,mixed> $target Other stored target. @return SchemaNativeEntity A stored relation of table 1, as Tables 2.4.0 keeps it. */
	private function relationColumn(array $target = []): SchemaNativeEntity {
		return new SchemaNativeEntity(['id' => 3, 'tableId' => 1, 'title' => 'Client', 'type' => 'relation', 'subtype' => '', 'technicalName' => 'client',
			'customSettings' => $target + ['relationType' => 'table', 'targetId' => 5, 'labelColumn' => 51, 'width' => 300, 'targetSetBy' => 'alice']]);
	}

	/** @param SchemaFlow $flow Protocol. @param bool $create Whether the column is new. @param array<string,mixed> $args Request. @param array<string,mixed> $plan Approved plan. @return array<string,mixed> Confirmed answer. */
	private function answer(SchemaFlow $flow, bool $create, array $args, array $plan): array {
		return json_decode($flow->handle($this->action($create), $args + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice')['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
	}

	/** @param bool $create Whether the column is new. @return CreateColumnAction|UpdateColumnAction Real action over the native state of the scene. */
	private function action(bool $create): CreateColumnAction|UpdateColumnAction {
		$reader = new SchemaTargetReader($this->scene->services);
		if ($this->scene->scoped !== null) $reader = new ScopedSchemaTargetReader($reader, $this->scene->scoped, new TableQueryScope($this->scene->scoped, $this->createMock(TableMetadataServices::class)));
		$parts = [$this->scene->preparation, new SchemaNativeWriter($this->scene->services), new SchemaObservation($reader, $this->scene->gate)];
		return $create ? new CreateColumnAction(...$parts) : new UpdateColumnAction(...$parts);
	}

	/** @param (\Closure():void)|null $race What happens in Tables between the check of the approved plan and the native write. @return SchemaFlow Real confirmation protocol with the schema grant. */
	private function flow(?\Closure $race = null): SchemaFlow {
		$config = (new InMemoryConfig())->mock($this);
		$grants = InMemoryConfig::policy($config, new InMemoryOAuthStore());
		$grants->setGrant('alice', 'tables', 'schema', true);
		$capabilities = $this->createMock(TablesWriteCapabilities::class);
		$capabilities->method('keys')->willReturn(['tables.native_schema_api']);
		$capabilities->method('supports')->willReturn(true);
		$capabilities->method('profile')->willReturn('2.3.2');
		$gateway = $race === null ? new SchemaGateway() : new class($race) extends SchemaGateway {
			/** @param \Closure():void $race Concurrent change. */
			public function __construct(private \Closure $race) {}
			/** @param SchemaAction $action Action. @param array<string,mixed> $prepared Prepared state. @param string $uid Actor. @return int|null Native result. */
			public function apply(SchemaAction $action, array $prepared, string $uid): ?int { ($this->race)(); return parent::apply($action, $prepared, $uid); }
		};
		return new SchemaFlow($gateway, new PlanState($config), $grants, $this->createMock(TablesSessionGuard::class), $capabilities,
			new CapabilityRegistry([$capabilities], $this->createMock(LoggerInterface::class)));
	}

	/** @return object Native ColumnService that stores what it receives, as Tables does, and remembers every call. */
	private function recorder(): object {
		return $this->scene->columnService = new class($this->scene) {
			/** @var list<array<string,mixed>> Fields of each native write. */
			public array $calls = [];
			/** @var (\Closure():void)|null What happens in Tables between the last read of the column by the app and the update of ColumnService. */
			public ?\Closure $race = null;
			/** @var (\Closure():void)|null What happens in Tables right after the write. */
			public ?\Closure $later = null;
			/** @param SchemaPreparationScene $scene Native state. */
			public function __construct(private SchemaPreparationScene $scene) {}
			/** @param string $uid Actor. @param int $tableId Table. @param int|null $viewId View. @param object $dto Native fields. @param list<int> $views Views. @return SchemaNativeEntity New column. */
			public function create(string $uid, int $tableId, ?int $viewId, object $dto, array $views): SchemaNativeEntity {
				return $this->store(30, ['id' => 30, 'tableId' => $tableId, 'type' => $dto->getType(), 'subtype' => $dto->getSubtype()], $uid, $dto);
			}
			/**
			 * @param int $id Column.
			 * @param string $uid Actor.
			 * @param object $dto Native fields.
			 * @return SchemaNativeEntity Changed column: as the native entity, only what differs from the column it read is written.
			 */
			public function update(int $id, string $uid, object $dto): SchemaNativeEntity {
				$read = $this->scene->columnState[$id] ?? null;
				$this->scene->columnState = [];
				if ($this->race !== null) ($this->race)();
				$now = $this->scene->entities['column'][$id]->data;
				$text = ($read ?? $this->scene->entities['column'][$id])->getCustomSettings();
				$stored = $this->scene->entities['column'][$id]->storedSettings;
				$read = $read === null ? $now : $read->data;
				$changed = array_filter($this->store($id, $read, $uid, $dto)->data, static fn (mixed $value, string $field): bool => $value !== ($read[$field] ?? null), ARRAY_FILTER_USE_BOTH);
				$sent = NativeRelationAuthor::authorize($dto->getCustomSettings(), $uid, $text);
				if ($sent !== null) unset($changed['customSettings']);
				if ($sent !== null && $sent !== $text) $changed['customSettings'] = json_decode($sent, true);
				$this->scene->entities['column'][$id] = new SchemaNativeEntity($changed + $now);
				if (!isset($changed['customSettings'])) $this->scene->entities['column'][$id]->storedSettings = $stored;
				if ($this->later !== null) ($this->later)();
				return $this->scene->entities['column'][$id];
			}
			/** @param int $id Column. @param array<string,mixed> $data Stored fields. @param string $uid Actor. @param object $dto Native fields. @return SchemaNativeEntity Stored column. */
			private function store(int $id, array $data, string $uid, object $dto): SchemaNativeEntity {
				$settings = $dto->getCustomSettings() === null ? null : json_decode($dto->getCustomSettings(), true);
				$this->calls[] = ['title' => $dto->getTitle(), 'technicalName' => $dto->getTechnicalName(), 'customSettings' => $settings];
				$data = ['title' => $dto->getTitle(), 'technicalName' => $dto->getTechnicalName() ?? $data['technicalName'] ?? 'column_' . $id,
					'customSettings' => $settings === null ? [] : $settings + ['targetSetBy' => $uid]] + $data;
				return $this->scene->entities['column'][$id] = new SchemaNativeEntity($data);
			}
		};
	}
}
