<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Forms;

require_once __DIR__ . '/../../Tools/Forms/NativeFormsFixture.php';

use OCA\Forms\Db\Form;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Modules\Forms\Cloning\{CloneFlow, CloneFormHandler, CloneFormPreview, CloneQuestionHandler, CloneQuestionPreview};
use OCA\Mcp\Modules\Forms\Creation\CreateFormContext;
use OCA\Mcp\Modules\Forms\Editing\EditContext;
use OCA\Mcp\Modules\Forms\FormsModule;
use OCA\Mcp\Modules\Forms\Integration\{CloneNative, EditNativeFactory, FormsCreateNativeFactory};
use OCA\Mcp\Modules\Forms\Tools\{CloneForm, CloneQuestion};
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Native-shaped in-memory source with distinct side effects for form and question copies. */
final class CloneHarness {
	public array $forms;
	public array $questions;
	public array $shares = [1 => [['id' => 1, 'shareWith' => 'fixture-private-link']]];
	public bool $allowed = true;
	public bool $writeAllowed = true;
	public string $version = '5.5.2';
	public string $copySuffix = 'Copy';
	public array $copyFields = [];
	public array $copyShares = [];
	public int $copySubmissions = 0;
	public bool $breakCopy = false;
	public bool $changeSourceOnFormCopy = false;
	public array $calls = [];

	public function __construct() {
		$this->forms = [1 => [
			'id' => 1, 'ownerId' => 'bob', 'hash' => 'fixture-private-form', 'title' => 'Survey',
			'description' => 'About', 'submissionMessage' => 'Thanks', 'state' => 0,
			'lockedBy' => null, 'lockedUntil' => 0, 'lastUpdated' => 5,
			'access' => ['permitAllUsers' => true, 'showToAllUsers' => true], 'expires' => 20, 'opens' => 10,
			'isAnonymous' => true, 'submitMultiple' => true, 'allowEditSubmissions' => true, 'showExpiration' => true,
			'fileId' => 9, 'fileFormat' => 'csv', 'maxSubmissions' => 12, 'allowComments' => true,
			'confirmationEmailEnabled' => true, 'confirmationEmailSubject' => 'private subject',
			'confirmationEmailBody' => 'private body', 'confirmationEmailQuestionId' => 3,
		]];
		$this->questions = [1 => [
			['id' => 3, 'formId' => 1, 'order' => 1, 'type' => 'short', 'name' => 'email',
				'text' => 'Email', 'description' => '', 'extraSettings' => ['validationType' => 'email'], 'isRequired' => true, 'options' => []],
			['id' => 4, 'formId' => 1, 'order' => 2, 'type' => 'grid', 'name' => 'vote',
				'text' => 'Team & scores', 'description' => 'Structure', 'extraSettings' => ['questionType' => 'radio'], 'isRequired' => true,
				'options' => [
					['id' => 5, 'questionId' => 4, 'order' => 1, 'text' => 'Team A', 'optionType' => 'row'],
					['id' => 6, 'questionId' => 4, 'order' => 1, 'text' => 'Yes', 'optionType' => 'column'],
				]],
		]];
	}

	/** @return Form Authorized synthetic form. */
	public function getFormIfAllowed(int $id, string $permission): Form {
		if (!$this->allowed || $permission !== 'edit' || !isset($this->forms[$id])) {
			throw new \RuntimeException('Private native denial');
		}
		$form = new Form();
		$form->setId($id);
		$form->data = $this->forms[$id];
		return $form;
	}

	/** @return array Active questions and options. */
	public function getQuestions(int $id): array { return $this->questions[$id]; }
	/** @return array Native shares. */
	public function getShares(int $id): array { return $this->shares[$id] ?? []; }
	/** @return array Native permission set. */
	public function getPermissions(Form $form): array { return ['edit']; }
	/** @return bool Whether the source is archived. */
	public function isFormArchived(Form $form): bool { return $form->data['state'] === 2; }
	/** @return bool Native email setting. */
	public function getAllowConfirmationEmail(): bool { return true; }
	/** @return array Native owner readback. */
	public function getForm(Form $form): array { return $form->read() + ['submissionCount' => $form->getId() === 1 ? 8 : $this->copySubmissions]; }

	/** @return DataResponse Native-shaped create, including an unverified copy when requested by the test. */
	public function newForm(int $fromId): DataResponse {
		$this->calls[] = ['form', $fromId];
		$id = max(array_keys($this->forms)) + 1;
		$this->forms[$id] = $this->copyFields + [
			'id' => $id, 'ownerId' => 'alice', 'hash' => 'copy-' . $id, 'title' => $this->forms[$fromId]['title'] . ' - ' . $this->copySuffix,
			'state' => 0, 'lockedBy' => null, 'lockedUntil' => 0, 'lastUpdated' => 6, 'fileId' => null, 'fileFormat' => null,
			'access' => ['permitAllUsers' => false, 'showToAllUsers' => false], 'expires' => 0, 'opens' => 0,
			'isAnonymous' => false, 'submitMultiple' => false, 'allowEditSubmissions' => false, 'showExpiration' => false,
			'confirmationEmailQuestionId' => 100 * $id + 3,
		] + $this->forms[$fromId];
		$this->shares[$id] = $this->copyShares;
		$this->questions[$id] = array_map(fn (array $question): array => $this->copyQuestion($question, $id, 100 * $id + $question['id']), $this->questions[$fromId]);
		if ($this->breakCopy) {
			array_pop($this->questions[$id]);
		}
		if ($this->changeSourceOnFormCopy) {
			$this->forms[$fromId]['description'] = 'Source changed after the attempt';
		}
		return new DataResponse(['id' => $id], 201);
	}

	/** @return DataResponse Synthetic native insert and new editing lock. */
	public function newQuestion(int $formId, int $fromId, int $position): DataResponse {
		$this->calls[] = ['question', $formId, $fromId, $position];
		$questions = array_column($this->questions[$formId], null, 'id');
		$id = max(array_keys($questions)) + 1;
		$copy = $this->copyQuestion($questions[$fromId], $formId, $id);
		$copy['order'] = $position;
		foreach ($questions as &$question) {
			if ($question['order'] >= $position) {
				$question['order']++;
			}
		}
		unset($question);
		if ($this->breakCopy) {
			$copy['extraSettings'] = [];
		}
		$this->questions[$formId] = [...array_values($questions), $copy];
		$this->forms[$formId]['lockedBy'] = 'alice';
		$this->forms[$formId]['lockedUntil'] = PHP_INT_MAX;
		$this->forms[$formId]['lastUpdated']++;
		return new DataResponse(['id' => $id], 201);
	}

	/** @return array Native copy with distinct entity identities. */
	private function copyQuestion(array $question, int $formId, int $id): array {
		$question['formId'] = $formId;
		$question['id'] = $id;
		foreach ($question['options'] as &$option) {
			$option['questionId'] = $id;
			$option['id'] += 10 * $id;
		}
		return $question;
	}

	/** @return CloneFlow Real clone flow using the synthetic native controller and service. */
	public function flow(TestCase $test, PlanState $tokens): CloneFlow {
		$create = $test->getMockBuilder(FormsCreateNativeFactory::class)->disableOriginalConstructor()->getMock();
		$edit = $test->getMockBuilder(EditNativeFactory::class)->disableOriginalConstructor()->getMock();
		$l10n = $test->getMockBuilder(IL10N::class)->getMock();
		$l10n->method('t')->with('Copy')->willReturnCallback(fn (): string => $this->copySuffix);
		$create->method('open')->willReturn(new CreateFormContext($this->version, $this, $this, $this, $this, $this, $this, $this, l10n: $l10n));
		$edit->method('open')->willReturn(new EditContext($this->version, $this, $this, $this, $this, $this, $this));
		$assertAllowed = function (): void {
			if (!$this->writeAllowed) {
				throw new ToolFailure('Write revoked before copying.');
			}
		};
		$create->method('assertAllowed')->willReturnCallback($assertAllowed);
		$edit->method('assertAllowed')->willReturnCallback($assertAllowed);
		return new CloneFlow(new CloneNative($create, $edit), $tokens);
	}

	/** @return FormsModule Real module with the two clone tools. */
	public function module(TestCase $test, PlanState $tokens): FormsModule {
		$flow = $this->flow($test, $tokens);
		$tools = [
			CloneForm::class => new CloneForm(new CloneFormHandler($flow), new CloneFormPreview($flow)),
			CloneQuestion::class => new CloneQuestion(new CloneQuestionHandler($flow), new CloneQuestionPreview($flow)),
		];
		return new FormsModule(new class($tools) implements ContainerInterface {
			public function __construct(private array $tools) {}
			public function get(string $id): mixed { return $this->tools[$id] ?? throw new \LogicException($id); }
			public function has(string $id): bool { return isset($this->tools[$id]); }
		});
	}
}
