<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Integration;

use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Forms\Creation\CreateFormContext;
use OCA\Mcp\Modules\Forms\Editing\{EditContext, EditValues};
use OCA\Mcp\Modules\Forms\FormsVersionProfiles;
use OCA\Mcp\Modules\Forms\Presentation\CloneMessages;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;

/** Uses the proven actor-specific Forms graphs and the native clone calls exactly once. */
final class CloneNative {
	/**
	 * @param FormsCreateNativeFactory $create Native creation admission and controller.
	 * @param EditNativeFactory $edit Native edit admission and controller.
	 */
	public function __construct(private FormsCreateNativeFactory $create, private EditNativeFactory $edit) {}

	/**
	 * @param string $uid Actor.
	 * @param bool $formCopy Whether native creation must be allowed.
	 * @return CreateFormContext|EditContext Exact captured native graph.
	 */
	public function open(string $uid, bool $formCopy): CreateFormContext|EditContext {
		$context = $formCopy ? $this->create->open($uid) : $this->edit->open($uid);
		if (!FormsVersionProfiles::supportsCloning($context->version)) {
			throw new ToolFailure(CloneMessages::unavailable());
		}
		return $context;
	}

	/**
	 * @param CreateFormContext|EditContext $context Actor-bound graph.
	 * @param int $id Form to reauthorize and snapshot.
	 * @param bool $new Whether to verify the new form's response count.
	 * @return array Private state. Native tokens and raw text never enter public outputs.
	 */
	public function read(CreateFormContext|EditContext $context, int $id, bool $new = false): array {
		try {
			$form = $context->service->getFormIfAllowed($id, Constants::PERMISSION_EDIT);
			if (!$form instanceof Form || $form->getId() !== $id) {
				throw new ToolFailure(CloneMessages::refused());
			}
			$header = $form->read();
			$questions = $context->service->getQuestions($id);
			if (count($questions) > StructureState::MAX_ITEMS) {
				throw new ToolFailure(CloneMessages::limit());
			}
			$questionIds = $optionIds = [];
			foreach ($questions as &$question) {
				if ($question['formId'] !== $id || $question['id'] <= 0 || $question['order'] <= 0 || isset($questionIds[$question['id']])) {
					throw new ToolFailure(CloneMessages::refused());
				}
				$questionIds[$question['id']] = true;
				if (count($question['options']) > StructureState::MAX_ITEMS) {
					throw new ToolFailure(CloneMessages::limit());
				}
				foreach ($question['options'] as $option) {
					if ($option['questionId'] !== $question['id'] || $option['id'] <= 0 || isset($optionIds[$option['id']])) {
						throw new ToolFailure(CloneMessages::refused());
					}
					$optionIds[$option['id']] = true;
				}
				unset($question['accept']); // Derived from extraSettings, not stored by the clone.
				usort($question['options'], static fn (array $a, array $b): int => [$a['order'], $a['id']] <=> [$b['order'], $b['id']]);
			}
			unset($question);
			usort($questions, static fn (array $a, array $b): int => [$a['order'], $a['id']] <=> [$b['order'], $b['id']]);
			$shares = $context->service->getShares($id);
			usort($shares, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
			$permissions = $context->service->getPermissions($form);
			sort($permissions);
			$state = ['form' => $header, 'questions' => $questions, 'shares' => $shares, 'permissions' => $permissions,
				'emailAllowed' => $context->config->getAllowConfirmationEmail(), 'archived' => $context->service->isFormArchived($form),
				'active' => $header['state'] === Constants::FORM_STATE_ACTIVE];
			if (strlen(EditValues::json($state)) > 1048576) {
				throw new ToolFailure(CloneMessages::limit());
			}
			if ($new) {
				$state['submissions'] = $context->service->getForm($form)['submissionCount'] ?? null;
			}
			return EditValues::canonical($state);
		} catch (ToolFailure $error) {
			throw $error;
		} catch (\Throwable) {
			throw new ToolFailure(CloneMessages::refused());
		}
	}

	/**
	 * @param string $uid Actor.
	 * @param CreateFormContext|EditContext $context Native graph to reauthorize.
	 */
	public function assertAllowed(string $uid, CreateFormContext|EditContext $context): void {
		if ($context instanceof CreateFormContext) {
			$this->create->assertAllowed($uid, $context);
		} else {
			$this->edit->assertAllowed($uid, $context);
		}
	}

	/**
	 * @param CreateFormContext|EditContext $context Reauthorized native graph.
	 * @param int $id Source form.
	 * @param int|null $question Source question, or null for form clone.
	 * @param int|null $position Native question order when cloning a question.
	 * @return int Native created identity.
	 */
	public function apply(CreateFormContext|EditContext $context, int $id, ?int $question, ?int $position): int {
		$response = $question === null
			? $context->controller->newForm(fromId: $id)
			: $context->controller->newQuestion(formId: $id, fromId: $question, position: $position);
		if (!$response instanceof DataResponse || $response->getStatus() !== Http::STATUS_CREATED
			|| !is_int($created = $response->getData()['id'] ?? null) || $created <= 0) {
			throw new \UnexpectedValueException('Unconfirmed native clone');
		}
		return $created;
	}
}
