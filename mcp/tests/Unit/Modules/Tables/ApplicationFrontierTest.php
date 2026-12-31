<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Tables;

use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState};
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, UncertainWriteFailure};
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Tables\Presentation\{ApplicationMessages, ApplicationPlanRenderer, ApplicationSchema, SchemaMessages};
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Refusals before native writes and partial or uncertain outcomes after an incomplete write. */
final class ApplicationFrontierTest extends TestCase {
	public function testChangingTheRequestedNameRequiresAFreshPlan(): void {
		$rig = new ApplicationHarness();
		[$preview, $write] = $this->flow($rig);
		$args = ['application_id' => 5, 'name' => 'Approved'];
		$plan = $preview->preview($args, 'alice', ApplicationSchema::UPDATE);
		$args['name'] = 'Different';
		$this->expectException(PlanChanged::class);
		try {
			$write->write($args + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice', ApplicationSchema::UPDATE);
		} finally {
			self::assertSame(0, $rig->writes);
		}
	}

	public function testMissingPlanStateIsAnArgumentError(): void {
		$rig = new ApplicationHarness();
		[, $write] = $this->flow($rig);
		$this->expectException(ArgumentValidationException::class);
		$write->write(['application_id' => 5, 'name' => 'Changed', 'confirm' => true], 'alice', ApplicationSchema::UPDATE);
	}

	public function testStringConfirmationIsRefusedBeforeCheckingThePlan(): void {
		$rig = new ApplicationHarness();
		[, $write] = $this->flow($rig);
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(ApplicationMessages::refused());
		$write->write(['application_id' => 5, 'name' => 'Changed', 'confirm' => 'true'], 'alice', ApplicationSchema::UPDATE);
	}

	#[DataProvider('unexpectedReadback')]
	public function testReadbackReportsNativeDivergence(string $change, string $outcome): void {
		$rig = new ApplicationHarness();
		$rig->scope = ['3', '9'];
		$nodes = [['id' => 3, 'type' => 0, 'permissions' => 1], ['id' => 9, 'type' => 0, 'permissions' => 1]];
		$rig->setNodes($nodes);
		$rig->afterWrite = static function (ApplicationHarness $rig) use ($change, $nodes): void {
			switch ($change) {
				case 'owner': $rig->context['owner'] = 'bob'; break;
				case 'scope': $rig->setNodes([...$nodes, ['id' => 99, 'type' => 0, 'permissions' => 1]]); break;
				case 'settings': $rig->context['description'] = 'Different'; break;
				case 'pages': $rig->context['pages'][6]['content'][55]['order'] = 11; break;
				case 'order':
					$nodes[0]['permissions'] = 5;
					$rig->setNodes(array_reverse($nodes));
					break;
			}
		};
		[$preview, $write] = $this->flow($rig);
		$tool = $change === 'order' ? ApplicationSchema::ITEMS : ApplicationSchema::UPDATE;
		$args = ['application_id' => 5] + ($change === 'order'
			? ['changes' => [['action' => 'set_permissions', 'type' => 'table', 'id' => 3, 'permissions' => ['update']]]]
			: ['name' => 'Changed']);
		$plan = $preview->preview($args, 'alice', $tool);
		if ($outcome === 'uncertain') $this->expectException(UncertainWriteFailure::class);
		try {
			$reply = $write->write($args + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice', $tool);
			self::assertSame($outcome, json_decode($reply['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR)['status']);
		} finally {
			self::assertSame(1, $rig->writes);
		}
	}

	/** @return iterable<string,array{string,string}> Independently observed changes. */
	public static function unexpectedReadback(): iterable {
		yield 'owner' => ['owner', 'uncertain'];
		yield 'scope' => ['scope', 'uncertain'];
		yield 'settings' => ['settings', 'partial'];
		yield 'pages' => ['pages', 'partial'];
		yield 'item order' => ['order', 'partial'];
	}

	#[DataProvider('invalidCreationSettings')]
	public function testCreationChecksTheIconAndLineEndings(array $settings, string $message): void {
		[$preview] = $this->flow(new ApplicationHarness());
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage($message);
		$preview->preview(['name' => 'Planning'] + $settings, 'alice', ApplicationSchema::CREATE);
	}

	/** @return iterable<string,array{array,string}> Independently invalid settings. */
	public static function invalidCreationSettings(): iterable {
		yield 'valid syntax but missing icon' => [['icon' => 'does-not-exist'], ApplicationMessages::icon()];
		yield 'existing file with invalid syntax' => [['icon' => './apps'], ApplicationMessages::icon()];
		yield 'CRLF in description' => [['description' => "Hello\r\nworld"], ApplicationMessages::descriptionLineEndings()];
	}

	public function testLargeAudienceIsRefusedBeforePlanning(): void {
		$rig = new ApplicationHarness();
		foreach (range(1, 51) as $index) {
			$rig->shares[] = ['sender' => 'alice', 'receiverType' => 'user', 'receiver' => 'user-' . $index, 'receiverDisplayName' => 'User ' . $index];
		}
		[$preview] = $this->flow($rig);
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(ApplicationMessages::budget());
		$preview->preview(['application_id' => 5, 'name' => 'Changed'], 'alice', ApplicationSchema::UPDATE);
	}

	#[DataProvider('unavailableNativeSession')]
	public function testReadRequiresTheExactVersionAndTheActorsSession(string $version, bool $sessionAllowed, string $message): void {
		$rig = new ApplicationHarness();
		$rig->version = $version;
		$rig->sessionAllowed = $sessionAllowed;
		[, , $reader] = $this->flow($rig);
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage($message);
		$reader->read(5, 'alice');
	}

	/** @return iterable<string,array{string,bool,string}> Independent reasons to refuse the native read. */
	public static function unavailableNativeSession(): iterable {
		yield 'unpinned version' => ['2.5.1', true, ApplicationMessages::refused()];
		yield 'session' => ['2.5.0', false, 'Session mismatch'];
	}

	public function testAnImportedOrphanIsListedWithoutATitleAndCanBeRemoved(): void {
		$rig = new ApplicationHarness();
		$rig->setNodes([['id' => 7, 'type' => 0, 'permissions' => 1], ['id' => 7, 'type' => 1, 'permissions' => 1]]);
		$rig->missingViews = [7];
		$rig->moreContexts[] = array_replace($rig->context, ['id' => 6, 'nodes' => [], 'pages' => []]);
		[$preview, $writer, $reader] = $this->flow($rig);
		$listing = self::payload($reader->listing([], 'alice'))['applications'];
		self::assertSame([5, 6], array_column($listing, 'id'));
		$items = self::payload($reader->read(5, 'alice'))['application']['items'];
		self::assertSame($listing[0]['items'], $items);
		$missing = ['type' => 'view', 'id' => 7, 'permissions' => ['read'], 'available' => false];
		self::assertSame($missing, $items[1]);
		$args = ['application_id' => 5, 'changes' => [['action' => 'remove', 'type' => 'view', 'id' => 7]]];
		$tool = ApplicationSchema::ITEMS;
		$plan = $preview->preview($args, 'alice', $tool);
		self::assertSame([$missing], $plan['removed']);
		self::assertStringContainsString('View #7: Unavailable', ApplicationPlanRenderer::render($plan));
		$outcome = self::payload($writer->write($args + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice', $tool));
		self::assertSame('applied', $outcome['status']);
		self::assertSame(['table'], array_column($outcome['application']['items'], 'type'));
	}

	public function testAnImportedOrphanCannotHaveItsPermissionsChanged(): void {
		$rig = new ApplicationHarness();
		$rig->setNodes([['id' => 7, 'type' => 1, 'permissions' => 5]]);
		$rig->missingViews = [7];
		[$preview] = $this->flow($rig);
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(ApplicationMessages::refused());
		$preview->preview(['application_id' => 5, 'changes' => [
			['action' => 'set_permissions', 'type' => 'view', 'id' => 7, 'permissions' => ['read']],
		]], 'alice', ApplicationSchema::ITEMS);
	}

	public function testOtherMapperFailuresStillRefuseTheList(): void {
		$rig = new ApplicationHarness();
		$rig->setNodes([['id' => 9, 'type' => 1, 'permissions' => 1]]);
		$rig->brokenViews = [9];
		[, , $reader] = $this->flow($rig);
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(SchemaMessages::incompatible());
		$reader->listing([], 'alice');
	}

	#[DataProvider('reductions')]
	public function testRemovingOrReducingAnExistingItemRequiresRead(string $action, array $rights): void {
		$rig = new ApplicationHarness();
		$rig->setNodes([['id' => 7, 'type' => 0, 'permissions' => 5]]);
		$rig->unreadable = [7];
		[$preview] = $this->flow($rig);
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(ApplicationMessages::refused());
		$preview->preview(['application_id' => 5, 'changes' => [
			['action' => $action, 'type' => 'table', 'id' => 7] + $rights,
		]], 'alice', ApplicationSchema::ITEMS);
	}

	/** @return iterable<string,array{string,array}> Reductions that would otherwise disclose the item title. */
	public static function reductions(): iterable {
		yield 'remove' => ['remove', []];
		yield 'reduce' => ['set_permissions', ['permissions' => []]];
	}

	public function testPlanTargetMarksHiddenCharacters(): void {
		$rig = new ApplicationHarness();
		$rig->context['name'] = "Plan\u{202E}ning";
		[$preview] = $this->flow($rig);
		$plan = $preview->preview(['application_id' => 5, 'name' => 'Changed'], 'alice', ApplicationSchema::UPDATE);
		self::assertSame('Plan�ning', $plan['target']['title']);
		self::assertTrue($plan['targetInexact']);
	}

	public function testListFollowsStartPageOrderInsteadOfMapperOrRelationOrder(): void {
		$rig = new ApplicationHarness();
		$rig->setNodes([['id' => 7, 'type' => 0, 'permissions' => 1], ['id' => 9, 'type' => 1, 'permissions' => 1]]);
		$rig->context['pages'][6]['content'][56]['order'] = 5;
		$rig->context['nodes'] = array_reverse($rig->context['nodes'], true);
		[, , $reader] = $this->flow($rig);
		$items = self::payload($reader->read(5, 'alice'))['application']['items'];
		self::assertSame([9, 7], array_column($items, 'id'));
	}

	/** @param array $reply MCP reply. @return array Tool result payload. */
	private static function payload(array $reply): array {
		return json_decode($reply['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
	}

	/** @param ApplicationHarness $rig Native fixture. @return array Confirmation and read services. */
	private function flow(ApplicationHarness $rig): array {
		return array_values($rig->services($this, new PlanState((new InMemoryConfig())->mock($this))));
	}
}
