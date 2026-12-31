<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Integration;

use OCA\Forms\Constants;
use OCA\Forms\Db\{OptionMapper, QuestionMapper, SubmissionMapper, UploadedFileMapper};
use OCA\Forms\Helper\FilePathHelper;
use OCA\Mcp\Access\Guests\GuestRestrictions;
use OCA\Mcp\Access\Policy\PolicyResolver;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Forms\Editing\EditValues;
use OCA\Mcp\Modules\Forms\FormsVersionProfiles;
use OCA\Mcp\Modules\Forms\Presentation\DeleteFormMessages;
use OCA\Mcp\Modules\Forms\Presentation\StructureMessages;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;

/** Gives the confirmed owner-only flow the exact collaborators used for native form deletion. */
class DeleteFormNative {
	/**
	 * @param FormsServices $forms Proven request-native service and mapper.
	 * @param IUserSession $session Actual web-session identity.
	 * @param GuestRestrictions $guests Native Guests app restrictions.
	 * @param PolicyResolver $policy Effective grants as of each frontier.
	 * @param DeleteFormFiles $files Native Files side-effect admission.
	 */
	public function __construct(private FormsServices $forms, private IUserSession $session,
		private GuestRestrictions $guests, private PolicyResolver $policy, private DeleteFormFiles $files) {}

	/**
	 * @param string $actor Authenticated owner.
	 * @return array Request-local native context under the fresh delete grant.
	 */
	public function open(string $actor): array {
		return FormsCalls::run(function () use ($actor): array {
			$canReadFiles = $this->admit($actor);
			$native = $this->forms->open($actor);
			if (!FormsVersionProfiles::supportsDeletion($native['version'])) {
				throw new ToolFailure(DeleteFormMessages::unavailable());
			}
			$container = $this->container();
			return $native + ['actor' => $actor, 'canReadFiles' => $canReadFiles,
				'paths' => $container->get(FilePathHelper::class),
				'uploads' => $container->get(UploadedFileMapper::class),
				'submissions' => $container->get(SubmissionMapper::class),
				'questions' => $container->get(QuestionMapper::class),
				'options' => $container->get(OptionMapper::class)];
		});
	}

	/** @return ContainerInterface Native Forms dependency resolver. */
	protected function container(): ContainerInterface {
		return (new \OCP\AppFramework\App('forms'))->getContainer();
	}

	/**
	 * @param string $actor Actual account.
	 * @return bool Whether the actor may see names in an upload-folder refusal.
	 */
	private function admit(string $actor): bool {
		if ($actor === '' || $this->session->getUser()?->getUID() !== $actor || !$this->guests->allowsApp($actor, 'forms')) {
			throw new ToolFailure(DeleteFormMessages::refused());
		}
		$policy = $this->policy->begin($actor, [], [], false);
		try {
			if ($policy->resolveEffective('forms', 'delete')->allowed !== true) {
				throw new ToolFailure(DeleteFormMessages::refused());
			}
			return $policy->resolveEffective('files', 'read')->allowed === true && $this->guests->allowsApp($actor, 'files');
		} finally {
			$policy->close();
		}
	}

	/**
	 * @param array $context Actor-bound native graph.
	 * @param int $id Requested form identity.
	 * @return array Native form, questions, options and shares. Only sanitized projections are public.
	 */
	public function read(array $context, int $id): array {
		return FormsCalls::run(function () use ($context, $id): array {
			$form = $this->target($context, $id);
			$this->assertNoResponses($context, $id);
			$this->files->assertNoNodes($context['paths'], $context['uploads'], $context['actor'], $id, $context['canReadFiles']);
			$questions = $context['questions']->findByForm($id, true);
			$shares = $context['service']->getShares($id);
			if (count($questions) > 200 || count($shares) > 200) {
				throw new ToolFailure(DeleteFormMessages::limit());
			}
			$options = $context['options']->findByQuestions(array_map(static fn (object $q): int => $q->getId(), $questions));
			$state = [
				'form' => $form->read(), 'questions' => self::rows(array_map(static fn (object $q): array => $q->read(), $questions)),
				'shares' => self::rows($shares), 'options' => self::rows(array_map(static fn (object $o): array => $o->read(), $options)),
				'archived' => $form->getState() === Constants::FORM_STATE_ARCHIVED,
			];
			if (strlen(EditValues::json($state)) > 1048576) {
				throw new ToolFailure(DeleteFormMessages::limit());
			}
			return EditValues::canonical($state);
		});
	}

	/**
	 * @param array $context Actor-bound graph.
	 * @param int $id Requested form identity.
	 * @return object Closed or archived form owned by the actor.
	 */
	private function target(array $context, int $id): object {
		$form = $context['service']->getFormIfAllowed($id);
		if ($form->getId() !== $id || $form->getOwnerId() !== $context['actor']) {
			throw new ToolFailure(DeleteFormMessages::refused());
		}
		if (!in_array($form->getState(), [Constants::FORM_STATE_CLOSED, Constants::FORM_STATE_ARCHIVED], true)) {
			throw new ToolFailure(DeleteFormMessages::state());
		}
		if (StructureState::lockedByOther($form->read(), $context['actor'])) {
			throw new ToolFailure(StructureMessages::locked());
		}
		return $form;
	}

	/**
	 * @param array $context Actor-bound graph.
	 * @param int $id Form to count.
	 */
	private function assertNoResponses(array $context, int $id): void {
		if ($context['submissions']->countSubmissions($id) !== 0) {
			throw new ToolFailure(DeleteFormMessages::responses());
		}
	}

	/**
	 * @param array $rows Native rows with numeric IDs.
	 * @return array Rows in stable identity order for review and verification.
	 */
	private static function rows(array $rows): array {
		usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
		return $rows;
	}

	/**
	 * @param array $context Actor-bound graph of the reviewed plan.
	 * @param int $id Reviewed form identity.
	 * @return object Last authorized snapshot passed to the pinned native delete.
	 */
	public function beforeDelete(array $context, int $id): object {
		return FormsCalls::run(function () use ($context, $id): object {
			$fresh = $this->open($context['actor']);
			if ($fresh['service'] !== $context['service'] || $fresh['version'] !== $context['version']) {
				throw new ToolFailure(DeleteFormMessages::refused());
			}
			$form = $this->target($fresh, $id);
			$this->files->assertNoNodes($fresh['paths'], $fresh['uploads'], $fresh['actor'], $id, $fresh['canReadFiles']);
			$this->assertNoResponses($fresh, $id);
			return $form;
		});
	}

	/**
	 * @template T
	 * @param string $actor Authenticated owner.
	 * @param callable():T $work Last verification and write.
	 * @return T Write outcome.
	 */
	public function locked(string $actor, callable $work): mixed {
		return $this->files->locked($actor, $work);
	}

	/**
	 * @param array $context Actor-bound graph.
	 * @param object $form Last owner-authorized snapshot.
	 * @return bool Native deletion observed through the mapper, independent of ACL changes.
	 */
	public function apply(array $context, object $form): bool {
		$context['service']->deleteForm($form);
		$id = $form->getId();
		try {
			$context['mapper']->findById($id);
		} catch (DoesNotExistException) {
			return $context['submissions']->countSubmissions($id) === 0
				&& $context['questions']->findByForm($id, true) === []
				&& $context['service']->getShares($id) === [];
		}
		return false;
	}
}
