<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

require_once __DIR__ . '/../../Modules/Forms/LinkHarness.php';

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\Forms\Integration\StructureCapabilities;
use OCA\Mcp\Modules\Forms\Sharing\LinkFlow;
use OCA\Mcp\Tests\Integration\Compat\LegacyCatalogContract;
use OCA\Mcp\Tests\Unit\Contract\Oracle\{CriticalFlow, EffectsGate, FlowRunner};
use OCA\Mcp\Tests\Unit\Modules\Forms\LinkHarness;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Exercises the real MCP gates, normalizing the credential before writing the transcript. */
final class FormsLinkEffectsContractTest extends TestCase {
	/** @return void Independent grant, shared plan, native changes, and a redacted transcript for each write. */
	public function testPublicLinkEffects(): void {
		$operations = [LinkFlow::CREATE => 'create-link', LinkFlow::REVOKE => 'revoke-link'];
		self::assertSame(LegacyCatalogContract::FORMS_LINK_TOOLS_1_8_0, array_fill_keys(array_keys($operations), 'link'));
		foreach ($operations as $tool => $name) {
			$rig = new LinkHarness();
			$gate = new EffectsGate($this);
			$apps = $this->createStub(IAppManager::class);
			$apps->method('getAppVersion')->willReturn('5.5.2');
			$apps->method('isEnabledForAnyone')->willReturn(true);
			$logger = new NullLogger();
			$gate->serve(fn (): array => [$rig->module($this, new PlanState($gate->config()))],
				static fn (): CapabilityRegistry => new CapabilityRegistry([new StructureCapabilities($apps, $logger, 35, static fn (): bool => true)], $logger));
			$gate->grant('forms', 'share', false);
			$args = static fn (): array => ['form_id' => 1] + ($tool === LinkFlow::CREATE ? [] : ['share_id' => $rig->ids()[0]]);
			$flow = (new CriticalFlow($name, $tool, 'forms', 'link', $args,
				static fn (): array => ['publicIds' => $rig->ids(), 'calls' => $rig->calls]))
				->hiding(static function () use ($rig): void { $rig->allowed = false; }, static function () use ($rig): void { $rig->allowed = true; })
				->changing(static function () use ($rig): void { $rig->expires += 3600; })
				->confirmingWith(static fn (object $body, array $arguments): array => $arguments + ['confirm' => true,
					'confirm_shared' => true, 'plan_state' => $body->result->structuredContent->plan_state])
				->normalizing(static fn (): array => array_fill_keys(array_values($rig->tokens), '<redacted-public-link>'));
			(new FlowRunner($this, $gate, 'forms'))->run($flow);
			$transcript = file_get_contents(__DIR__ . '/../effects/forms.' . $name . '.json');
			foreach ($rig->tokens as $secret) {
				self::assertFalse(str_contains($transcript, $secret));
				self::assertFalse(str_contains(json_encode($gate->logged(), JSON_THROW_ON_ERROR), $secret));
			}
		}
	}
}
