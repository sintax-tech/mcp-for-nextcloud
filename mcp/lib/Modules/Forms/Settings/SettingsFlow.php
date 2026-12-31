<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Settings;

use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Forms\Editing\EditSharedGuard;
use OCA\Mcp\Modules\Forms\Integration\CreateNativeThrottle;
use OCA\Mcp\Modules\Forms\Integration\SettingsNativeFactory;
use OCA\Mcp\Modules\Forms\Integration\SettingsState;
use OCA\Mcp\Modules\Forms\Presentation\FormsMessages;
use OCA\Mcp\Modules\Forms\Presentation\SettingsMessages;
use OCA\Mcp\Modules\Forms\Presentation\SettingsPlan;
use OCP\AppFramework\OCS\OCSBadRequestException;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\OCS\OCSNotFoundException;

/** Rechecks a signed plan under renewed policy and makes at most one native update. */
final class SettingsFlow {
	public function __construct(
		private SettingsNativeFactory $native,
		private SettingsState $states,
		private SettingsPlan $plans,
		private CreateNativeThrottle $throttle,
	) {}

	/** @return array<string,mixed> Complete inert preview. */
	public function preview(string $tool, array $arguments, string $actor): array {
		return $this->prepare($tool, $arguments, $actor)[2];
	}

	/** @return array<string,mixed> Verified, no-op or uncertain receipt. */
	public function handle(string $tool, array $arguments, string $actor): array {
		if (($arguments['confirm'] ?? null) !== true) {
			throw new ToolFailure(SettingsMessages::refused());
		}
		PlanState::require($arguments);
		[, $state, $plan] = $this->prepare($tool, $arguments, $actor);
		$this->assertMatch($plan, $arguments);
		if ($state['changes'] === []) {
			return $this->receipt('not_attempted', false, $plan['after']);
		}
		if (($shared = EditSharedGuard::confirm($plan, $arguments)) !== null) {
			return $shared;
		}

		$attempted = false;
		$id = $arguments['form_id'];
		try {
			$this->throttle->invoke(function () use ($tool, $arguments, $actor, $id, &$attempted, &$state): void {
				[$context, $state, $freshPlan] = $this->prepare($tool, $arguments, $actor);
				$this->assertMatch($freshPlan, $arguments);
				$attempted = true;
				$response = $context->controller->updateForm($id, $state['changes']);
				if ($response->getStatus() !== 200 || (int)$response->getData() !== $id) {
					throw new ToolFailure(SettingsMessages::uncertain());
				}
			}, static function (): void {});
			$context = $this->native->open($actor);
			$observed = $this->states->read($context, $id, $actor, $state['changes'], null, writable: false);
			$expectedFolder = $state['folder'];
			$actualFolder = $observed['folder'];
			$folderVerified = $expectedFolder === null || (
				$expectedFolder['id'] === ($actualFolder['id'] ?? null)
				&& ($expectedFolder['id'] === null || $expectedFolder['destination'] === ($actualFolder['name'] ?? null))
			);
			if ($folderVerified && $observed['known'] === $state['after']) {
				$notes = $state['count'] !== null && $state['changes']['maxSubmissions'] <= $state['count']
					? [SettingsMessages::limitReached()] : [];
				return $this->receipt('applied', true, SettingsPlan::visible(array_intersect_key($observed['known'], $state['changes'])), $notes, $id);
			}
		} catch (\Throwable $error) {
			if (!$attempted) {
				if ($error instanceof PlanChanged || $error instanceof ToolFailure) {
					throw $error;
				}
				throw new ToolFailure(SettingsMessages::refused(), 0, $error);
			}
			if (($error instanceof OCSBadRequestException || $error instanceof OCSForbiddenException || $error instanceof OCSNotFoundException)
				&& $this->unchangedAfterRefusal($actor, $id, $state)) {
				throw new ToolFailure(SettingsMessages::refused(), 0, $error);
			}
		}
		return $this->receipt('uncertain', true, []) + ['isError' => true];
	}

	/** Confirms that neither the form nor its upload folder changed during a definitive refusal. */
	private function unchangedAfterRefusal(string $actor, int $id, array $state): bool {
		try {
			$observed = $this->states->read($this->native->open($actor), $id, $actor, $state['changes'], null, writable: false);
			return $observed['fingerprint']['form'] === $state['fingerprint']['form']
				&& $observed['lastUpdated'] === $state['lastUpdated'] && $observed['folder'] === $state['folder'];
		} catch (\Throwable) {
			return false;
		}
	}

	/** @return array{SettingsContext,array<string,mixed>,array<string,mixed>} native graph, snapshot, public plan */
	private function prepare(string $tool, array $arguments, string $actor): array {
		$patch = SettingsInput::patch($tool, $arguments);
		$transition = $tool === SettingsInput::STATE ? $arguments['state'] : null;
		$id = $arguments['form_id'];
		try {
			$context = $this->native->open($actor);
			$state = $this->states->read($context, $id, $actor, $patch, $transition);
			return [$context, $state, $this->plans->of($tool, $id, $actor, $context->version, $transition, $patch, $state)];
		} catch (ToolFailure $error) {
			throw $error;
		} catch (\Throwable $error) {
			throw new ToolFailure(SettingsMessages::refused(), 0, $error);
		}
	}

	/** Requires the submitted plan to match a fresh authorized plan. */
	private function assertMatch(array $plan, array $arguments): void {
		if (!PlanState::matches($plan[PlanState::ARGUMENT], $arguments)) {
			throw new PlanChanged($plan);
		}
	}

	/** @return array<string,mixed> Finished tool result without raw native errors. */
	private function receipt(string $status, bool $attempted, array $observed, array $notes = [], ?int $id = null): array {
		return ToolResult::json(['status' => $status, 'nativeCallAttempted' => $attempted, 'observed' => $observed,
			'notice' => $status === 'uncertain' ? SettingsMessages::uncertain() : FormsMessages::NOTICE] + ($notes === [] ? [] : ['notes' => $notes])
			+ ($id === null ? [] : ['formId' => $id]));
	}
}
