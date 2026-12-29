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
