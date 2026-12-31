<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

require_once __DIR__ . '/../../Modules/Forms/ShareHarness.php';

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\Forms\Integration\StructureCapabilities;
use OCA\Mcp\Modules\Forms\Sharing\ShareFlow;
use OCA\Mcp\Tests\Integration\Compat\LegacyCatalogContract;
use OCA\Mcp\Tests\Unit\Contract\Oracle\{CriticalFlow, EffectsGate, FlowRunner};
use OCA\Mcp\Tests\Unit\Modules\Forms\ShareHarness;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Records the four admission, confirmation and effect paths through the real MCP endpoint. */
final class FormsShareEffectsContractTest extends TestCase {
	/** @return void Each write has its own independently observed receipt and effect transcript. */
	public function testSharingEffects(): void {
		$operations = [ShareFlow::ADD => 'share', ShareFlow::UPDATE => 'update-share',
			ShareFlow::REMOVE => 'unshare', ShareFlow::INSTANCE => 'set-instance-access'];
		self::assertSame(LegacyCatalogContract::FORMS_SHARE_TOOLS_1_8_0,
			[ShareFlow::LIST => 'read'] + array_fill_keys(array_keys($operations), 'share'));
		foreach ($operations as $tool => $name) {
			$rig = new ShareHarness();
			$gate = new EffectsGate($this);
			$apps = $this->createStub(IAppManager::class);
			$apps->method('getAppVersion')->willReturn('5.5.2');
			$apps->method('isEnabledForAnyone')->willReturn(true);
			$logger = new NullLogger();
			$gate->serve(fn () => [$rig->module($this, new PlanState($gate->config()))],
				static fn () => new CapabilityRegistry([new StructureCapabilities($apps, $logger, 35, static fn (): bool => true)], $logger));
			$args = static fn (): array => ['form_id' => 1] + match ($tool) {
				ShareFlow::ADD => ['recipient_type' => 'user', 'recipient_id' => $rig->calls === [] ? 'carol' : 'dana', 'permissions' => ['submit', 'results']],
				ShareFlow::UPDATE => ['share_id' => 11, 'permissions' => $rig->calls === [] ? ['submit', 'results'] : ['submit']],
				ShareFlow::REMOVE => ['share_id' => isset($rig->rows[11]) ? 11 : 12],
				ShareFlow::INSTANCE => ['permit_all_users' => $rig->calls === [], 'show_to_all_users' => false],
			};
			$flow = (new CriticalFlow($name, $tool, 'forms', 'share', $args,
				static fn (): array => ['access' => $rig->access, 'calls' => $rig->calls]))
				->hiding(static function () use ($rig): void { $rig->allowed = false; }, static function () use ($rig): void { $rig->allowed = true; })
				->changing(static function () use ($rig): void { $rig->title = 'Changed title'; })
				->confirmingWith(static fn (object $body, array $args): array => $args + ['confirm' => true,
					'confirm_shared' => true, 'plan_state' => $body->result->structuredContent->plan_state]);
			(new FlowRunner($this, $gate, 'forms'))->run($flow);
			self::assertNotSame([], $rig->calls);
		}
	}

	/** @return void Listing uses only the share grant and never discloses the public link credential. */
	public function testListUsesShareAndRedactsThePublicLink(): void {
		$rig = new ShareHarness();
		$gate = new EffectsGate($this);
		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('5.5.2');
		$apps->method('isEnabledForAnyone')->willReturn(true);
		$logger = new NullLogger();
		$gate->serve(fn () => [$rig->module($this, new PlanState($gate->config()))],
			static fn () => new CapabilityRegistry([new StructureCapabilities($apps, $logger, 35, static fn (): bool => true)], $logger));
		$gate->grant('forms', 'read', false);
		$reply = $gate->call(ShareFlow::LIST, ['form_id' => 1])['body']->result;
		self::assertStringContainsString('B�ob', $reply->content[0]->text);
		self::assertStringContainsString('"hasPublicLink": true', $reply->content[0]->text);
		self::assertStringNotContainsString('private-test-token', $reply->content[0]->text);
		$gate->grant('forms', 'share', false);
		self::assertSame('Unknown tool', $gate->call(ShareFlow::LIST, ['form_id' => 1])['body']->error->message);
	}
}
