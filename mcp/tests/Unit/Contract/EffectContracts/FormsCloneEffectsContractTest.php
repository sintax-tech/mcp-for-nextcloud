<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

require_once __DIR__ . '/../../Modules/Forms/CloneHarness.php';

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\Forms\Cloning\CloneFlow;
use OCA\Mcp\Modules\Forms\Integration\StructureCapabilities;
use OCA\Mcp\Tests\Integration\Compat\LegacyCatalogContract;
use OCA\Mcp\Tests\Unit\Contract\Oracle\{CriticalFlow, EffectsGate, FlowRunner};
use OCA\Mcp\Tests\Unit\Modules\Forms\CloneHarness;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Exercises the protocol, grants, confirmation, replay and native copy observations. */
final class FormsCloneEffectsContractTest extends TestCase {
	/** @return void One transcript per clone write, with a changing source and read refusal. */
	public function testCloneEffects(): void {
		foreach (LegacyCatalogContract::FORMS_CLONE_TOOLS_1_8_0 as $tool => $grant) {
			$form = $tool === CloneFlow::FORM;
			$gate = new EffectsGate($this);
			$rig = new CloneHarness();
			$apps = $this->createStub(IAppManager::class);
			$apps->method('getAppVersion')->willReturn('5.5.2');
			$apps->method('isEnabledForAnyone')->willReturn(true);
			$logger = new NullLogger();
			$gate->serve(fn (): array => [$rig->module($this, new PlanState($gate->config()))],
				static fn (): CapabilityRegistry => new CapabilityRegistry(
					[new StructureCapabilities($apps, $logger, 35, static fn (): bool => true)], $logger));
			$args = static fn (): array => ['form_id' => 1] + ($form ? [] : ['question_id' => 4, 'position' => 1]);
			$gate->grant('forms', $grant, true);
			$result = $gate->call($tool, $args())['body']->result;
			self::assertSame('Survey', $result->structuredContent->target->title);
			self::assertStringContainsString('Form #1: Survey', $result->content[0]->text);
			$flow = (new CriticalFlow($form ? 'clone-form' : 'clone-question', $tool, 'forms', $grant, $args,
				static fn (): array => ['formIds' => array_keys($rig->forms),
					'questionIds' => array_map(static fn (array $rows): array => array_column($rows, 'id'), $rig->questions), 'calls' => $rig->calls]))
				->hiding(static function () use ($rig): void { $rig->allowed = false; }, static function () use ($rig): void { $rig->allowed = true; })
				->changing(static function () use ($rig): void { $rig->forms[1]['title'] = 'Updated survey'; })
				->confirmingWith(static fn (object $body, array $arguments): array => $arguments + ['confirm' => true,
					'confirm_shared' => true, 'plan_state' => $body->result->structuredContent->plan_state]);
			(new FlowRunner($this, $gate, 'forms'))->run($flow);
		}
	}
}
