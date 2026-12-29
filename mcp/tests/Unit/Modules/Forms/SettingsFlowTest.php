<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Forms;

require_once __DIR__ . '/SettingsHarness.php';

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Forms\Presentation\SettingsMessages;
use OCA\Mcp\Modules\Forms\Settings\SettingsInput;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use PHPUnit\Framework\TestCase;

/** Tests settings input, stale plans, privacy, native access and confirmation effects. */
final class SettingsFlowTest extends TestCase {
	public function testDatesNeedAnExplicitTimezoneAndRejectRollover(): void {
		foreach (['2032-01-01T12:00:00', '2032-02-30T12:00:00Z', '2032-01-01T25:00:00+01:00'] as $date) {
			try {
				SettingsInput::patch(SettingsInput::CONFIGURE, ['opens' => $date]);
				self::fail('Invalid date admitted');
			} catch (ArgumentValidationException $error) {
				self::assertStringContainsString('opens', $error->getMessage());
			}
		}
		self::assertSame(['opens' => 0], SettingsInput::patch(SettingsInput::CONFIGURE, ['opens' => null]));
	}

	public function testDeadlineFitsTheNativeIntegerColumn(): void {
		$this->expectException(ArgumentValidationException::class);
		SettingsInput::patch(SettingsInput::CONFIGURE, ['expires' => '2040-01-01T00:00:00Z']);
	}

	public function testLegacyOpeningDateIsRefusedInPreview(): void {
		$native = new SettingsHarness('5.4.1');
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage(SettingsMessages::opens());
		$native->flow($this, $this->tokens())->preview(SettingsInput::CONFIGURE, ['form_id' => 1, 'opens' => '2032-01-01T12:00:00Z'], 'alice');
	}

	public function testNativeEditorWithoutResultsCanConfigureButCannotCountOrArchive(): void {
		$native = new SettingsHarness();
		$native->permissions = ['submit', 'edit'];
		$native->form->setOwnerId('bob');
		$flow = $native->flow($this, $this->tokens());
		$arguments = ['form_id' => 1, 'max_submissions' => 1];
		$plan = $flow->preview(SettingsInput::CONFIGURE, $arguments, 'alice');
		self::assertContains(SettingsMessages::noCount(), $plan['notes']);
		self::assertArrayNotHasKey('currentResponseCount', $plan);
		self::assertSame(0, $native->counts);
		$flow->handle(SettingsInput::CONFIGURE, $arguments + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice');
		self::assertSame([], $native->calls);
		$flow->handle(SettingsInput::CONFIGURE, $arguments + ['confirm' => true, 'confirm_shared' => true, 'plan_state' => $plan['plan_state']], 'alice');
		self::assertSame([[1, ['maxSubmissions' => 1]]], $native->calls);
		$this->expectExceptionMessage(SettingsMessages::owner());
		$flow->preview(SettingsInput::STATE, ['form_id' => 1, 'state' => 'archive'], 'alice');
	}

	public function testLimitWarningAndPrivacyAreBoundToThePlan(): void {
		$native = new SettingsHarness();
		$input = ['form_id' => 1, 'max_submissions' => 2];
		$plan = $native->flow($this, $this->tokens(), canCount: false)->preview(SettingsInput::CONFIGURE, $input, 'alice');
		self::assertArrayNotHasKey('currentResponseCount', $plan);
		self::assertSame(0, $native->counts);
		$plan = $native->flow($this, $this->tokens())->preview(SettingsInput::CONFIGURE, $input, 'alice');
		self::assertSame(3, $plan['currentResponseCount']);
		self::assertContains(SettingsMessages::limitReached(), $plan['notes']);
	}

	public function testInvalidRecipientRefusesBeforeCallingTheController(): void {
		$native = new SettingsHarness();
		$this->expectExceptionMessage(SettingsMessages::email());
		$native->flow($this, $this->tokens())->preview(SettingsInput::EMAIL,
			['form_id' => 1, 'enabled' => true, 'recipient_question_id' => 1234], 'alice');
	}

	private function tokens(): PlanState {
		return new PlanState((new InMemoryConfig())->mock($this));
	}
}
