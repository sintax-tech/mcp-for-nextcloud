<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\Tables\Integration\TablesWriteCapabilities;
use OCA\Mcp\Modules\Tables\Presentation\ApplicationSchema;
use OCA\Mcp\Tests\Integration\Compat\LegacyCatalogContract;
use OCA\Mcp\Tests\Unit\Contract\Oracle\{CriticalFlow, EffectsGate, FlowRunner};
use OCA\Mcp\Tests\Unit\Modules\Tables\ApplicationHarness;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Freezes the effect and refusal of the native application tools through JSON-RPC. */
final class TablesApplicationEffectsContractTest extends TestCase {
	public function testApplicationEffects(): void {
		foreach (LegacyCatalogContract::TABLES_APPLICATION_TOOLS_1_8_0 as $tool => $grant) {
			if ($grant === 'read') continue;
			$gate = new EffectsGate($this);
			$rig = new ApplicationHarness();
			$rig->setNodes([['id' => 3, 'type' => 0, 'permissions' => 1]]);
			$gate->serve(fn (): array => [$rig->module($this, new PlanState($gate->config()))], fn (): CapabilityRegistry => $this->capability());
			$args = static fn (): array => match ($tool) {
				ApplicationSchema::CREATE => ['name' => 'New planning', 'items' => [['type' => 'table', 'id' => 3]]],
				ApplicationSchema::UPDATE => ['application_id' => 5, 'name' => $rig->context['name'] . ' next'],
				ApplicationSchema::ITEMS => ['application_id' => 5, 'changes' => [
					['action' => 'set_permissions', 'type' => 'table', 'id' => 3,
						'permissions' => $rig->context['nodes'][30]['permissions'] === 1 ? ['update'] : ['read']],
				]],
			};
			// Keep input arguments identical across the stale plan check.
			$change = static function () use ($rig): void {
				$rig->context['description'] = 'Altered outside MCP';
			};
			$flow = (new CriticalFlow(str_replace('_', '-', substr($tool, strlen('tables_'))), $tool, 'tables', $grant, $args,
				static fn (): array => ['writes' => $rig->writes, 'context' => $rig->context]))
				->confirmingWith(static fn (object $body, array $input): array =>
					$input + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $body->result->structuredContent->plan_state]);
			if ($tool === ApplicationSchema::CREATE) {
				$flow->withoutPlanChanged('Creation has no existing application to change.')
					->hiding(static function () use ($rig): void { $rig->unmanaged = [3]; }, static function () use ($rig): void { $rig->unmanaged = []; });
			} else {
				$flow->changing($change)->hiding(static function () use ($rig): void { $rig->visible = false; },
					static function () use ($rig): void { $rig->visible = true; });
			}
			(new FlowRunner($this, $gate, 'tables'))->run($flow);
		}
	}

	/** @return CapabilityRegistry The complete pinned native API. */
	private function capability(): CapabilityRegistry {
		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('2.5.0');
		$apps->method('isEnabledForAnyone')->willReturn(true);
		$logger = new NullLogger();
		return new CapabilityRegistry([new TablesWriteCapabilities($apps, $logger, 35, static fn (): bool => true)], $logger);
	}
}
