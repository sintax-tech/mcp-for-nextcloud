<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Deletion;

use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState};
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, ToolResult, UncertainWriteFailure};
use OCA\Mcp\Modules\Forms\Integration\DeleteFormNative;
use OCA\Mcp\Modules\Forms\Presentation\{DeleteFormMessages, DeleteFormPlan};

/** Reviews one exact closed or archived form, then attempts a single owner-authorized deletion. */
final class DeleteFormFlow {
	public const TOOL = 'forms_delete_form';

	/**
	 * @param DeleteFormNative $native Pinned native admission, locking and deletion.
	 * @param PlanState $tokens Signed reviewed state.
	 */
	public function __construct(private DeleteFormNative $native, private PlanState $tokens) {}

	/**
	 * @param array $args Validated form identity.
	 * @param string $actor Authenticated owner.
	 * @return array Inert deletion plan.
	 */
	public function preview(array $args, string $actor): array {
		$context = $this->native->open($actor);
		return $this->plan($context, $args['form_id'], $actor);
	}

	/**
	 * @param array $args Validated confirmation and form identity.
	 * @param string $actor Authenticated owner.
	 * @return array Verified receipt or a separate shared confirmation prompt.
	 */
	public function handle(array $args, string $actor): array {
		if (($args['confirm'] ?? false) !== true) {
			throw new ToolFailure(DeleteFormMessages::refused());
		}
		PlanState::require($args);
		$context = $this->native->open($actor);
		$id = $args['form_id'];
		$plan = $this->review($context, $id, $actor, $args);
		if ($plan['shared'] && ($args['confirm_shared'] ?? false) !== true) {
			return ToolResult::json(['requiresConfirmation' => true, 'scope' => 'shared',
				'message' => DeleteFormMessages::shared(), 'plan' => $plan, PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]]);
		}
		$attempted = false;
		try {
			return $this->native->locked($actor, function () use ($id, $actor, $args, &$attempted): array {
				$context = $this->native->open($actor);
				$plan = $this->review($context, $id, $actor, $args);
				$form = $this->native->beforeDelete($context, $id);
				$attempted = true;
				if (!$this->native->apply($context, $form)) {
					throw new UncertainWriteFailure(DeleteFormMessages::uncertain());
				}
				return ToolResult::json(['status' => 'applied', 'deleted' => true, 'formId' => $id,
					'title' => $plan['target']['text'], 'permanent' => true, 'trash' => false]);
			});
		} catch (\Throwable $failure) {
			if ($attempted && !$failure instanceof UncertainWriteFailure) {
				throw new UncertainWriteFailure(DeleteFormMessages::uncertain());
			}
			throw $failure;
		}
	}

	/**
	 * @param array $context Actor-bound native graph.
	 * @param int $id Form identity.
	 * @param string $actor Owner of the form.
	 * @return array Public plan bound to native state.
	 */
	private function plan(array $context, int $id, string $actor): array {
		$state = $this->native->read($context, $id);
		$plan = DeleteFormPlan::of($state);
		if (strlen(DeleteFormPlan::render($plan)) > 65536) {
			throw new ToolFailure(DeleteFormMessages::limit());
		}
		return $plan + [PlanState::ARGUMENT => $this->tokens->of(self::TOOL, $actor, [$context['version'], $state])];
	}

	/**
	 * @param array $context Actor-bound native graph.
	 * @param int $id Form identity.
	 * @param string $actor Owner of the form.
	 * @param array $args Supplied plan token.
	 * @return array Reviewed plan when still current.
	 */
	private function review(array $context, int $id, string $actor, array $args): array {
		$plan = $this->plan($context, $id, $actor);
		if (!PlanState::matches($plan[PlanState::ARGUMENT], $args)) {
			throw new PlanChanged($plan);
		}
		return $plan;
	}
}
