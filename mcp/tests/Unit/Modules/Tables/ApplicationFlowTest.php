<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Mcp\Confirmation\{PlanCard, PlanCardRows, PlanChanged, PlanState, PlanText};
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, UncertainWriteFailure};
use OCA\Mcp\Modules\Tables\Applications\{ApplicationPreview, ApplicationReader, ApplicationWriter};
use OCA\Mcp\Modules\Tables\Presentation\{ApplicationPlanRenderer, ApplicationSchema};
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Exercises the real adapter's audience, permission checks, signed plans and verified outcomes. */
final class ApplicationFlowTest extends TestCase {
	public function testSignedAdditionAndRemovalUseTheRealAudience(): void {
		$rig = new ApplicationHarness();
		$rig->shares = [['id' => 7, 'sender' => 'alice', 'receiver' => 'staff', 'receiverType' => 'group', 'receiverDisplayName' => 'Team']];
		[$preview, $write] = $this->flow($rig);
		$tool = ApplicationSchema::ITEMS;
		$args = ['application_id' => 5, 'changes' => [['action' => 'add', 'id' => 9, 'type' => 'view', 'permissions' => ['create']]]];
		$plan = $preview->preview($args, 'alice', $tool);
		self::assertSame(['read', 'create'], $plan['added'][0]['permissions']);
		self::assertSame([['type' => 'group', 'id' => 'staff', 'label' => 'Team']], $plan['audience']['recipients']);
		$confirm = $args + ['confirm' => true, 'plan_state' => $plan['plan_state']];
		self::assertSame('shared', self::payload($write->write($confirm, 'alice', $tool))['scope']);
		self::assertSame(0, $rig->writes);
		$rig->shares[0]['receiver'] = 'new-group';
		try {
			$write->write($confirm + ['confirm_shared' => true], 'alice', $tool);
			self::fail('A changed audience required a fresh plan.');
		} catch (PlanChanged $changed) {
			self::assertSame('new-group', $changed->plan['audience']['recipients'][0]['id']);
			$confirm['plan_state'] = $changed->plan['plan_state'];
		}
		$receipt = self::payload($write->write($confirm + ['confirm_shared' => true], 'alice', $tool));
		self::assertSame('applied', $receipt['status']);
		self::assertSame([['id' => 9, 'type' => 1, 'permissions' => 3]], $rig->lastNodes);
		$args['changes'] = [['action' => 'remove', 'id' => 9, 'type' => 'view']];
		$plan = $preview->preview($args, 'alice', $tool);
		self::assertSame([9], array_column($plan['removed'], 'id'));
		self::assertStringContainsString('access through this application', $plan['notes'][0]);
		self::assertSame([], self::payload($write->write($args + ['confirm' => true, 'confirm_shared' => true,
			'plan_state' => $plan['plan_state']], 'alice', $tool))['application']['items']);
	}

	public function testMetadataUsesNullNodesAndPreservesNativeOrder(): void {
		$rig = new ApplicationHarness();
		$rig->setNodes([['id' => 3, 'type' => 0, 'permissions' => 1], ['id' => 9, 'type' => 1, 'permissions' => 5]]);
		$before = $rig->context;
		[$preview, $write, $reads] = $this->flow($rig);
		$args = ['application_id' => 5, 'name' => 'New Name'];
		$plan = $preview->preview($args, 'alice', ApplicationSchema::UPDATE);
		$receipt = self::payload($write->write($args + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice', ApplicationSchema::UPDATE));
		self::assertSame('applied', $receipt['status']);
		self::assertSame([3, 9], array_column($receipt['application']['items'], 'id'));
		self::assertNull($rig->lastNodes);
		self::assertSame($before['pages'], $rig->context['pages']);
		$rig->unreadable = [3];
		self::assertSame([9], array_column(self::payload($reads->read(5, 'alice'))['application']['items'], 'id'));
		$rig->scope = ['3'];
		self::assertSame([], self::payload($reads->listing([], 'alice'))['applications']);
	}

	public function testUnmanagedNodeAndApplicationAreRefusedBeforeWriting(): void {
		$rig = new ApplicationHarness();
		[$preview] = $this->flow($rig);
		$rig->manageContext = false;
		$this->refused(fn () => $preview->preview(['application_id' => 5, 'name' => 'New'], 'alice', ApplicationSchema::UPDATE));
		$rig->unmanaged = [9];
		$this->refused(fn () => $preview->preview(['name' => 'New', 'icon' => 'apps', 'items' => [['id' => 9, 'type' => 'table']]],
			'alice', ApplicationSchema::CREATE));
		self::assertSame(0, $rig->writes);
	}

	public function testCreateReportsSkippedItemsAndAnExceptionIsUncertain(): void {
		$rig = new ApplicationHarness();
		[$preview, $write] = $this->flow($rig);
		$rig->skipItem = true;
		$args = ['name' => 'Created', 'items' => [['id' => 9, 'type' => 'table']]];
		$plan = $preview->preview($args, 'alice', ApplicationSchema::CREATE);
		$confirmed = $args + ['confirm' => true, 'plan_state' => $plan['plan_state']];
		$answer = self::payload($write->write($confirmed, 'alice', ApplicationSchema::CREATE));
		self::assertSame('partial', $answer['status']);
		self::assertSame([], $answer['application']['items']);
		self::assertSame(1, $rig->writes);
		$rig->failWrite = true;
		$this->expectException(UncertainWriteFailure::class);
		$write->write($confirmed, 'alice', ApplicationSchema::CREATE);
	}

	public function testRestrictedActorCannotModifyAnApplicationOutsideTheSelectedTables(): void {
		$rig = new ApplicationHarness();
		$rig->scope = ['3'];
		[$preview] = $this->flow($rig);
		$this->refused(fn () => $preview->preview(['application_id' => 5, 'name' => 'New'], 'alice', ApplicationSchema::UPDATE));
		self::assertSame(0, $rig->writes);
	}

	public function testTheNativeReadAndWriteCatalogMatchesTheApprovedOperations(): void {
		$definitions = [];
		foreach (\OCA\Mcp\Modules\Tables\TablesToolCatalog::TOOLS as $class) {
			$definition = $class::definition();
			if (!in_array(\OCA\Mcp\Modules\Tables\Integration\ApplicationApi::KEY, $definition->requires, true)) continue;
			$definitions[$definition->name] = $definition->operation;
		}
		self::assertSame(\OCA\Mcp\Tests\Integration\Compat\LegacyCatalogContract::TABLES_APPLICATION_TOOLS_1_8_0, $definitions);
	}

	public static function uncertainTools(): iterable {
		yield 'create' => [ApplicationSchema::CREATE, ['name' => 'New']];
		yield 'metadata' => [ApplicationSchema::UPDATE, ['application_id' => 5, 'name' => 'New']];
		yield 'items' => [ApplicationSchema::ITEMS, ['application_id' => 5,
			'changes' => [['action' => 'add', 'type' => 'table', 'id' => 9]]]];
	}

	#[DataProvider('uncertainTools')]
	public function testNativeFailureIsIncomplete(string $tool, array $args): void {
		$rig = new ApplicationHarness();
		[$preview, $write] = $this->flow($rig);
		$plan = $preview->preview($args, 'alice', $tool);
		$rig->failWrite = true;
		$this->expectException(UncertainWriteFailure::class);
		$this->expectExceptionMessage('Tables could not verify the complete application change.');
		$write->write($args + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice', $tool);
	}

	public function testNamesAreMarkedForCardsWhenFlattened(): void {
		$rig = new ApplicationHarness();
		[$preview] = $this->flow($rig);
		$args = ['application_id' => 5, 'name' => 'New'];
		foreach (['Planning' => false, "Planning  for\n2027" => true] as $title => $inexact) {
			$rig->context['name'] = $title;
			$plan = $preview->preview($args, 'alice', ApplicationSchema::UPDATE);
			$body = PlanText::forCard(fn (): string => ApplicationPlanRenderer::render($plan));
			$card = PlanCard::make('plan', 'Update a Tables application', PlanCardRows::body($body, ApplicationSchema::UPDATE));
			self::assertSame($title, $plan['target']['title']);
			self::assertSame($inexact ? 'Tables application: Planning for 2027' : 'Tables application: **Planning**', $card['rows'][0]['text']);
			self::assertSame($inexact, $card['replyInChat'] ?? false);
		}
	}

	public static function guardedItems(): iterable {
		yield 'raising a managed application item still needs native item manage' => ['raise', null];
		yield 'new item outside scope' => ['add', ['3']];
		yield 'existing item outside scope' => ['rename', ['9']];
		yield 'creation in a restricted selection' => ['create', ['3']];
		yield 'view has a relation leaving the selection' => ['relation', ['3', '9', '12']];
		yield 'saved filter uses outside relation' => ['filter', ['3', '9', '12']];
		yield 'saved sort uses outside relation' => ['sort', ['3', '9', '12']];
	}

	#[DataProvider('guardedItems')]
	public function testItemPermissionAndScopeRefuseBeforeWriting(string $mode, ?array $scope): void {
		$rig = new ApplicationHarness();
		$rig->scope = $scope;
		$rig->setNodes([['id' => 3, 'type' => 0, 'permissions' => 1]]);
		$rig->unmanaged = $mode === 'raise' ? [3] : [];
		if ($mode === 'relation') $rig->viewColumns[9] = [12];
		if ($mode === 'filter') $rig->viewFilters[9] = [[['columnId' => 12]]];
		if ($mode === 'sort') $rig->viewSorts[9] = [['columnId' => 12]];
		$rig->columnMetadata[12] = ['tableId' => 9, 'type' => 'relation',
			'customSettings' => ['relationType' => 'table', 'targetId' => 99, 'labelColumn' => 99]];
		[$preview] = $this->flow($rig);
		$tool = match ($mode) { 'rename' => ApplicationSchema::UPDATE, 'create' => ApplicationSchema::CREATE, default => ApplicationSchema::ITEMS };
		$args = match ($mode) {
			'rename' => ['application_id' => 5, 'name' => 'New'],
			'create' => ['name' => 'New', 'items' => [['type' => 'table', 'id' => 3]]],
			'raise' => ['application_id' => 5, 'changes' => [['action' => 'set_permissions', 'type' => 'table', 'id' => 3, 'permissions' => ['manage']]]],
			'add' => ['application_id' => 5, 'changes' => [['action' => 'add', 'type' => 'table', 'id' => 9]]],
			default => ['application_id' => 5, 'changes' => [['action' => 'add', 'type' => 'view', 'id' => 9]]],
		};
		$this->expectException(ToolFailure::class);
		try { $preview->preview($args, 'alice', $tool); }
		finally { self::assertSame(0, $rig->writes); }
	}

	public static function sharedActors(): iterable {
		yield 'foreign owner alone' => ['bob', [], 'bob'];
		yield 'direct user' => ['alice', [['sender' => 'alice', 'receiver' => 'bob', 'receiverType' => 'user', 'receiverDisplayName' => 'Bob Example']], 'bob'];
		yield 'sender alone other than owner' => ['alice', [['sender' => 'bob', 'receiver' => 'alice', 'receiverType' => 'user', 'receiverDisplayName' => 'Alice']], 'bob'];
	}

	#[DataProvider('sharedActors')]
	public function testOtherOwnersUsersAndSendersRequireSharedConfirmation(string $owner, array $shares, string $affected): void {
		$rig = new ApplicationHarness();
		$rig->context['owner'] = $owner;
		$rig->shares = $shares;
		[$preview, $writer] = $this->flow($rig);
		$args = ['application_id' => 5, 'name' => 'Next'];
		$tool = ApplicationSchema::UPDATE;
		$plan = $preview->preview($args, 'alice', $tool);
		$text = ApplicationPlanRenderer::render($plan);
		self::assertStringContainsString($affected, $text);
		if (isset($shares[0]) && $shares[0]['receiver'] === 'bob') self::assertStringContainsString('Bob Example (ID: bob)', $text);
		self::assertTrue($plan['shared']);
		self::assertSame('shared', self::payload($writer->write($args + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice', $tool))['scope']);
		self::assertSame(0, $rig->writes);
	}

	public function testImportDuplicatesAreMergedWithNativePermissionsAndOrderOnReadsOnly(): void {
		$rig = new ApplicationHarness();
		$rig->setNodes([['id' => 7, 'type' => 0, 'permissions' => 1], ['id' => 5, 'type' => 1, 'permissions' => 1],
			['id' => 7, 'type' => 0, 'permissions' => 4]]);
		$rig->moreContexts[] = array_replace($rig->context, ['id' => 6, 'name' => 'Healthy', 'nodes' => [], 'pages' => []]);
		[$preview, , $reader] = $this->flow($rig);
		$rows = self::payload($reader->listing([], 'alice'))['applications'];
		self::assertSame([5, 6], array_column($rows, 'id'));
		self::assertSame([7, 5], array_column($rows[0]['items'], 'id'));
		self::assertSame(['read', 'update'], $rows[0]['items'][0]['permissions']);
		self::assertSame($rows[0]['items'], self::payload($reader->read(5, 'alice'))['application']['items']);
		$this->refused(fn () => $preview->preview(['application_id' => 5, 'name' => 'Next'], 'alice', ApplicationSchema::UPDATE));
	}

	public function testNamedForeignItemAndItsRawTitleAreBoundToThePlan(): void {
		$rig = new ApplicationHarness();
		$rig->foreign = [9];
		$rig->titles[9] = "Salary data\u{202E}";
		$rig->shares = [['sender' => 'alice', 'receiver' => 'staff', 'receiverType' => 'group', 'receiverDisplayName' => 'Payroll Staff']];
		[$preview, $writer] = $this->flow($rig);
		$tool = ApplicationSchema::ITEMS;
		$args = ['application_id' => 5, 'changes' => [['action' => 'add', 'type' => 'table', 'id' => 9, 'permissions' => ['manage']]]];
		$plan = $preview->preview($args, 'alice', $tool);
		self::assertSame("Salary data�", $plan['added'][0]['title']);
		self::assertTrue($plan['added'][0]['otherOwner']);
		$body = PlanText::forCard(fn (): string => ApplicationPlanRenderer::render($plan));
		$rows = iterator_to_array(PlanCardRows::body($body, $tool));
		$named = array_values(array_filter($rows, static fn (array $row): bool => str_contains($row['text'], 'Table #9: Salary data')));
		self::assertCount(1, $named);
		self::assertArrayHasKey(PlanText::ITEM, $named[0]);
		self::assertArrayHasKey(PlanText::INEXACT, $named[0]);
		self::assertStringContainsString('table owned by someone else', $named[0]['text']);
		foreach (['Payroll Staff (ID: staff)', 'owner has full access', 'direct share keep', 'Manage permits changing'] as $message) {
			self::assertStringContainsString($message, $body);
		}
		$rig->titles[9] = 'Updated salary data';
		$this->expectException(PlanChanged::class);
		try {
			$writer->write($args + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']], 'alice', $tool);
		} finally { self::assertSame(0, $rig->writes); }
	}

	/** @param callable $call Native-bound attempt. @return void */
	private function refused(callable $call): void {
		try { $call(); self::fail('Expected a refusal.'); }
		catch (ToolFailure $error) { self::assertStringContainsString('unavailable', $error->getMessage()); }
	}

	/** @param ApplicationHarness $rig Fake native state. @return array Application flow parts. */
	private function flow(ApplicationHarness $rig): array {
		return array_values($rig->services($this, new PlanState((new InMemoryConfig())->mock($this))));
	}

	/** @param array $reply MCP reply. @return array Tool result payload. */
	private static function payload(array $reply): array {
		return json_decode($reply['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
	}
}
