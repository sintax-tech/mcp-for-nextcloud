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
use OCA\Mcp\Tests\Unit\Mcp\Activity\ReadsWriteOutcome;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\Share\IShare;
use PHPUnit\Framework\TestCase;

/** Tests settings input, stale plans, privacy, native access and confirmation effects. */
final class SettingsFlowTest extends TestCase {
	use ReadsWriteOutcome;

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

	public function testTitleChangeUsesNativeFolderPrecheckAndReadsBack(): void {
		$native = new SettingsHarness();
		$native->paths = new class {
			public array $destinations = [];
			public function getAllFormFoldersById(int $id, string $owner): array { return []; }
			public function getFormUploadedFilesFolderPath(object $form): string {
				return $this->destinations[] = 'Forms/1 - ' . $form->getTitle();
			}
		};
		$flow = $native->flow($this, $this->tokens());
		$args = ['form_id' => 1, 'title' => 'Renamed'];
		$plan = $flow->preview(SettingsInput::CONFIGURE, $args, 'alice');
		self::assertContains(SettingsMessages::rename(), $plan['notes']);
		$result = $flow->handle(SettingsInput::CONFIGURE, $args + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice');
		self::assertSame('Renamed', self::receipt($result)['observed']['title']);
		self::assertSame([[1, ['title' => 'Renamed']]], $native->calls);
		self::assertSame(array_fill(0, 4, 'Forms/1 - Renamed'), $native->paths->destinations);
		$flow->preview(SettingsInput::CONFIGURE, $args, 'alice');
		self::assertCount(4, $native->paths->destinations);
	}

	public function testResponseCountIsRecheckedWithoutExpiringThePlan(): void {
		$native = new SettingsHarness();
		$flow = $native->flow($this, $this->tokens());
		$args = ['form_id' => 1, 'max_submissions' => 4];
		$plan = $flow->preview(SettingsInput::CONFIGURE, $args, 'alice');
		self::assertNotContains(SettingsMessages::limitReached(), $plan['notes']);
		$native->responses = 4;
		$native->form->fields['lastUpdated'] = 2;
		$result = $flow->handle(SettingsInput::CONFIGURE, $args + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice');
		self::assertSame(3, $native->counts);
		self::assertSame('applied', self::receipt($result)['status']);
		self::assertContains(SettingsMessages::limitReached(), self::receipt($result)['notes']);
	}

	public function testPublicLinkWarningRespectsTheNativeVersionBoundary(): void {
		foreach (['5.4.2' => true, '5.5.0' => true, '5.5.1' => false, '5.5.2' => false] as $version => $warns) {
			$native = new SettingsHarness($version);
			$native->allowPublicLink = false;
			$native->shares = [['shareType' => IShare::TYPE_LINK]];
			$plan = $native->flow($this, $this->tokens())->preview(SettingsInput::CONFIGURE,
				['form_id' => 1, 'submit_multiple' => false], 'alice');
			self::assertSame($warns, in_array(SettingsMessages::publicLink(), $plan['notes'], true), $version);
		}
	}

	public function testWarningsShowRecipientAndNativeSubmissionConsequences(): void {
		$native = new SettingsHarness();
		$native->shares = [['shareType' => IShare::TYPE_LINK]];
		$flow = $native->flow($this, $this->tokens());
		$plan = $flow->preview(SettingsInput::CONFIGURE,
			['form_id' => 1, 'opens' => '2032-01-01T09:00:00-03:00', 'submit_multiple' => false], 'alice');
		self::assertSame(SettingsMessages::noDate(), $plan['before']['opens']);
		self::assertSame('2032-01-01T12:00:00+00:00', $plan['after']['opens']);
		self::assertContains(SettingsMessages::scheduledOpening(), $plan['notes']);
		self::assertContains(SettingsMessages::publicLink(), $plan['notes']);
		$email = $flow->preview(SettingsInput::EMAIL, SettingsHarness::arguments()[SettingsInput::EMAIL], 'alice');
		self::assertStringNotContainsString("\u{202E}", $email['recipientQuestionText']);
		self::assertStringContainsString('address', $email['recipientQuestionText']);
		self::assertContains(SettingsMessages::unverifiedRecipient(), $email['notes']);
	}

	public function testNativeRefusalRequiresReadbackBeforeClaimingNoChange(): void {
		$native = new SettingsHarness();
		$native->updateError = new OCSForbiddenException('private upstream reason');
		$flow = $native->flow($this, $this->tokens());
		$args = SettingsHarness::arguments()[SettingsInput::CONFIGURE];
		$plan = $flow->preview(SettingsInput::CONFIGURE, $args, 'alice');
		$args += ['confirm' => true, 'plan_state' => $plan['plan_state']];
		try {
			$flow->handle(SettingsInput::CONFIGURE, $args, 'alice');
			self::fail('Expected a definitive refusal');
		} catch (ToolFailure $error) {
			self::assertSame(SettingsMessages::refused(), $error->getMessage());
		}
		$native->applyBeforeError = true;
		self::assertSame('uncertain', self::receipt($flow->handle(SettingsInput::CONFIGURE, $args, 'alice'))['status']);
	}

	/** @return void Every settings write that fails after Forms stored it is uncertain, not a refusal. */
	public function testEverySettingStoredBeforeAFailureIsUncertain(): void {
		foreach (SettingsHarness::arguments() as $tool => $args) {
			$native = new SettingsHarness();
			$flow = $native->flow($this, $this->tokens());
			$plan = $flow->preview($tool, $args, 'alice');
			$native->updateError = new OCSForbiddenException('private upstream reason');
			$native->applyBeforeError = true;
			$answer = self::incompleteAnswer(static fn (): array => $flow->handle($tool, $args + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice'));
			self::assertSame('uncertain', self::receipt($answer)['status'], $tool);
		}
	}

	private static function receipt(array $result): array {
		return json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
	}

	private function tokens(): PlanState {
		return new PlanState((new InMemoryConfig())->mock($this));
	}
}
