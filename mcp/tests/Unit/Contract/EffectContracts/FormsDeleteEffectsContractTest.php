<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

require_once __DIR__ . '/../../Modules/Forms/DeleteFormHarness.php';

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\Forms\Integration\StructureCapabilities;
use OCA\Mcp\Tests\Integration\Compat\LegacyCatalogContract;
use OCA\Mcp\Tests\Unit\Contract\Oracle\{CriticalFlow, EffectsGate, FlowRunner};
use OCA\Mcp\Tests\Unit\Modules\Forms\DeleteFormHarness;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Records the reviewed permanent deletion, its guard and native readback through JSON-RPC. */
final class FormsDeleteEffectsContractTest extends TestCase {
	public function testDeleteEffects(): void {
		foreach (LegacyCatalogContract::FORMS_DELETE_TOOLS_1_8_0 as $tool => $grant) {
			$gate = new EffectsGate($this);
			$rig = new DeleteFormHarness();
			$apps = $this->createStub(IAppManager::class);
			$apps->method('getAppVersion')->willReturn('5.5.2');
			$apps->method('isEnabledForAnyone')->willReturn(true);
			$logger = new NullLogger();
			$gate->serve(fn (): array => [$rig->module($this, new PlanState($gate->config()))],
				static fn (): CapabilityRegistry => new CapabilityRegistry(
					[new StructureCapabilities($apps, $logger, 35, static fn (): bool => true)], $logger));
			$gate->grant('forms', $grant, true);
			$result = $gate->call($tool, ['form_id' => 5])['body']->result;
			self::assertSame('Trial', $result->structuredContent->target->text);
			self::assertStringContainsString('Form #5: Trial', $result->content[0]->text);
			$flow = (new CriticalFlow('delete-form', $tool, 'forms', $grant, static fn (): array => ['form_id' => $rig->exists ? 5 : 6],
				static fn (): array => ['exists' => $rig->exists, 'calls' => $rig->calls]))
				->hiding(static function () use ($rig): void { $rig->allowed = false; }, static function () use ($rig): void { $rig->allowed = true; })
				->changing(static function () use ($rig): void { $rig->header['title'] = 'Changed form'; })
				->confirmingWith(static fn (object $body, array $args): array =>
					$args + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $body->result->structuredContent->plan_state]);
			(new FlowRunner($this, $gate, 'forms'))->run($flow);
		}
	}
}
