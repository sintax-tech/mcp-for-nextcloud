<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Cloning;

use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState};
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, ToolResult, UncertainWriteFailure};
use OCA\Mcp\Modules\Forms\Creation\CreateFormContext;
use OCA\Mcp\Modules\Forms\Integration\{CloneNative, StructureState};
use OCA\Mcp\Modules\Forms\Presentation\{CloneMessages, ClonePlan};
use OCA\Mcp\Platform\Text\VisibleText;

/** Confirms the signed native source state and verifies one native clone. */
final class CloneFlow {
	public const FORM = 'forms_clone_form';
	public const QUESTION = 'forms_clone_question';

	/**
	 * @param CloneNative $native Actor-bound native clone and snapshots.
	 * @param PlanState $tokens Signed plan fingerprints.
	 */
	public function __construct(private CloneNative $native, private PlanState $tokens) {}

	/**
	 * @param string $tool Published clone action.
	 * @param array $args Validated arguments.
	 * @param string $uid Actor.
	 * @return array Inert plan with a source fingerprint.
	 */
	public function preview(string $tool, array $args, string $uid): array {
		return $this->prepare($tool, $args, $uid)[2];
	}

	/**
	 * @param string $tool Published clone action.
	 * @param array $args Validated confirmation.
	 * @param string $uid Actor.
	 * @return array Verified native receipt or a shared confirmation request.
	 */
	public function handle(string $tool, array $args, string $uid): array {
		if (($args['confirm'] ?? null) !== true) {
			throw new ToolFailure(CloneMessages::refused());
		}
		PlanState::require($args);
		[$context, $source, $plan, $question] = $this->prepare($tool, $args, $uid);
		if (!PlanState::matches($plan[PlanState::ARGUMENT], $args)) {
			throw new PlanChanged($plan);
		}
		if ($plan['shared'] && ($args['confirm_shared'] ?? false) !== true) {
			return ToolResult::json(['requiresConfirmation' => true, 'scope' => 'shared', 'message' => CloneMessages::confirmShared(),
				'plan' => $plan, PlanState::ARGUMENT => $plan[PlanState::ARGUMENT]]);
		}
		$this->native->assertAllowed($uid, $context);
		$id = null;
		try {
			$id = $this->native->apply($context, $args['form_id'], $question['id'] ?? null, $plan['position'] ?? null);
			$after = $this->native->read($context, $args['form_id']);
			if ($question === null) {
				$copy = $this->native->read($context, $id, true);
				if (CloneVerification::form($source, $after, $copy, $uid)) {
					return ToolResult::json(['status' => 'applied', 'formId' => $id, 'submissionCount' => 0, 'private' => true,
						'title' => VisibleText::markControls($copy['form']['title']),
						'confirmationEmail' => $plan['confirmationEmail'], 'notes' => $plan['notes']]);
				}
			} elseif (CloneVerification::question($source, $after, $question, $id, $plan['position'], $uid)) {
				return ToolResult::json(['status' => 'applied', 'formId' => $args['form_id'], 'questionId' => $id,
					'position' => $plan['position'], 'title' => $plan['questionText'], 'notes' => $plan['notes']]);
			}
		} catch (\Throwable) {
			// A partial native clone must never be retried or represented as a verified copy.
		}
		throw new UncertainWriteFailure(CloneMessages::uncertain($id, $question !== null));
	}

	/**
	 * @param string $tool Published clone action.
	 * @param array $args Validated request.
	 * @param string $uid Actor.
	 * @return array Native graph, exact private state, public plan and optional source question.
	 */
	private function prepare(string $tool, array $args, string $uid): array {
		$formCopy = $tool === self::FORM;
		$context = $this->native->open($uid, $formCopy);
		$source = $this->native->read($context, $args['form_id']);
		$form = $source['form'];
		$thirdParty = $form['ownerId'] !== $uid;
		$plan = ['action' => $tool, 'formId' => $form['id'], 'target' => ['title' => VisibleText::markControls($form['title'], multiline: true)],
			'shared' => $thirdParty, 'notes' => $formCopy ? CloneMessages::formEffects() : CloneMessages::questionEffects()];
		if ($thirdParty) {
			$plan['sourceOwner'] = VisibleText::markControls($form['ownerId']);
		}
		$question = null;
		if ($context instanceof CreateFormContext) {
			$suffix = $context->l10n?->t('Copy');
			if ($suffix === null) {
				throw new ToolFailure(CloneMessages::unavailable());
			}
			$copyTitle = $form['title'] . ' - ' . $suffix;
			if (mb_strlen($copyTitle, 'UTF-8') > 256) {
				throw new ToolFailure(CloneMessages::titleLimit());
			}
			$plan['copyTitle'] = VisibleText::markControls($copyTitle, multiline: true);
			$plan['questionCount'] = count($source['questions']);
			$plan['confirmationEmail'] = ['enabled' => $form['confirmationEmailEnabled'],
				'allowedByServer' => $source['emailAllowed'],
				'copiesRecipientQuestion' => in_array($form['confirmationEmailQuestionId'], array_column($source['questions'], 'id'), true)];
		} else {
			if ($source['archived'] || StructureState::lockedByOther($form, $uid) || count($source['questions']) >= StructureState::MAX_ITEMS) {
				throw new ToolFailure(CloneMessages::questionUnavailable());
			}
			$question = StructureState::question($source, $args['question_id']);
			if ($question === null) {
				throw new ToolFailure(CloneMessages::refused());
			}
			$end = $source['questions'][count($source['questions']) - 1]['order'] + 1;
			if ($end > 2147483647) {
				throw new ToolFailure(CloneMessages::limit());
			}
			$plan['questionId'] = $question['id'];
			$plan['questionText'] = VisibleText::markControls($question['text'], multiline: true);
			$plan['position'] = min($end, $args['position'] ?? $end);
			$plan['shared'] = $thirdParty || $source['shares'] !== [] || ($form['access']['permitAllUsers'] ?? false);
			$plan['active'] = $source['active'];
		}
		$plan[PlanState::ARGUMENT] = $this->tokens->of($tool, $uid, [$context->version, $source, $plan]);
		if (strlen(ClonePlan::render($plan)) > 131072) {
			throw new ToolFailure(CloneMessages::limit());
		}
		return [$context, $source, $plan, $question];
	}
}
