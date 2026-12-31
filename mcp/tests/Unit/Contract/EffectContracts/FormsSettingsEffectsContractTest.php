<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

require_once __DIR__ . '/../../Modules/Forms/SettingsHarness.php';

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\Forms\Integration\StructureCapabilities;
use OCA\Mcp\Modules\Forms\Settings\SettingsInput;
use OCA\Mcp\Tests\Integration\Compat\LegacyCatalogContract;
use OCA\Mcp\Tests\Unit\Contract\Oracle\CriticalFlow;
use OCA\Mcp\Tests\Unit\Contract\Oracle\EffectsGate;
use OCA\Mcp\Tests\Unit\Contract\Oracle\FlowRunner;
use OCA\Mcp\Tests\Unit\Modules\Forms\SettingsHarness;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Freezes the three settings effects through the real MCP endpoint admission and plan gate. */
final class FormsSettingsEffectsContractTest extends TestCase {
	public function testSettingsPlansAndNativeEffects(): void {
		$operations = [
			SettingsInput::CONFIGURE => ['configure', ['expires' => 1956562200]],
			SettingsInput::STATE => ['set-state', ['state' => 1]],
			SettingsInput::EMAIL => ['set-confirmation-email', ['confirmationEmailBody' => 'Thanks.', 'confirmationEmailEnabled' => true,
				'confirmationEmailQuestionId' => 17, 'confirmationEmailSubject' => 'Receipt']],
		];
		self::assertSame(LegacyCatalogContract::FORMS_TOOLS_1_8_0, array_fill_keys(array_keys($operations), 'settings'));
		foreach ($operations as $tool => [$name, $expected]) {
			$forms = new SettingsHarness();
			$gate = new EffectsGate($this);
			$logger = new NullLogger();
			$apps = $this->createStub(IAppManager::class);
			$apps->method('getAppVersion')->willReturn('5.5.2');
			$apps->method('isEnabledForAnyone')->willReturn(true);
			$gate->serve(fn () => [$forms->module($this, new PlanState($gate->config()))],
				fn () => new CapabilityRegistry([new StructureCapabilities($apps, $logger, 35, static fn (): bool => true)], $logger));
			$flow = (new CriticalFlow($name, $tool, 'forms', 'settings', SettingsHarness::arguments()[$tool],
				static fn () => ['settings' => $forms->form->fields, 'calls' => $forms->calls]))
				->changing(static function () use ($forms): void { $forms->form->fields['title'] = 'Renamed elsewhere'; })
				->withoutVisibility('The target is a native Forms entity and its native edit access is rechecked.');
			(new FlowRunner($this, $gate, 'forms'))->run($flow);
			self::assertSame([[1, $expected]], $forms->calls);
		}
	}
}
