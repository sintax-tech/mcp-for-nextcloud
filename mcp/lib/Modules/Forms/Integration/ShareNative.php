<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Integration;

use OCA\Forms\Constants;
use OCA\Forms\Controller\ApiController;
use OCA\Forms\Controller\ShareApiController;
use OCA\Forms\Db\Form;
use OCA\Forms\Db\ShareMapper;
use OCA\Forms\Service\CirclesService;
use OCA\Forms\Service\ConfigService;
use OCA\Forms\Service\SubmissionService;
use OCA\Forms\Service\UploadedFilesShareService;
use OCA\Mcp\Access\Guests\GuestRestrictions;
use OCA\Mcp\Access\Policy\PolicyResolver;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Forms\Presentation\ShareMessages;
use OCP\AppFramework\App;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Services\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Security\ISecureRandom;
use OCP\Share\IShare;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/** Opens an owner-authorized Forms graph and calls only the pinned public controller signatures. */
class ShareNative {
	/**
	 * @param FormsServices $forms Actor-verified native Forms services.
	 * @param IUserSession $session Live authenticated Nextcloud actor.
	 * @param GuestRestrictions $guests Per-actor native app restriction.
	 * @param PolicyResolver $policy Current MCP sharing grant.
	 */
	public function __construct(private FormsServices $forms, private IUserSession $session,
		private GuestRestrictions $guests, private PolicyResolver $policy) {}

	/**
	 * @param string $actor Authenticated owner user ID.
	 * @param int $id Exact form ID.
	 * @return array{form:Form, access:array, shares:array, archived:bool, config:ConfigService, graph:array, get:callable} Fresh native state.
	 */
	public function open(string $actor, int $id): array {
		return $this->openAuthorized($actor, $id, 'share');
	}

	/**
	 * @param string $actor Authenticated owner user ID.
	 * @param int $id Exact form ID.
	 * @return array Fresh native state authorized under the separate public-link grant.
	 */
	public function openLink(string $actor, int $id): array {
		return $this->openAuthorized($actor, $id, 'link');
	}

	/**
	 * @param string $actor Authenticated owner user ID.
	 * @param int $id Exact form ID.
	 * @param string $operation Required MCP sharing operation.
	 * @return array Fresh native owner-only state for the requested grant.
	 */
	private function openAuthorized(string $actor, int $id, string $operation): array {
		return FormsCalls::run(function () use ($actor, $id, $operation): array {
			if ($actor === '' || $this->session->getUser()?->getUID() !== $actor || !$this->guests->allowsApp($actor, 'forms')) {
				throw new ToolFailure(ShareMessages::refused());
			}
			$policy = $this->policy->begin($actor, [], [], false);
			try {
				if ($policy->resolveEffective('forms', $operation)->allowed !== true) {
					throw new ToolFailure(ShareMessages::refused());
				}
			} finally {
				$policy->close();
			}
			$graph = $this->forms->open($actor);
			if ($graph['version'] !== StructureCapabilities::SHARE_VERSION) {
				throw new ToolFailure(ShareMessages::refused());
			}
			$service = $graph['service'];
			$form = $service->getFormIfAllowed($id);
			if (!$form instanceof Form || $form->getId() !== $id || $form->getOwnerId() !== $actor) {
				throw new ToolFailure(ShareMessages::refused());
			}
			$c = (new App('forms'))->getContainer();
			$get = static fn (string $type): object => $c->get($type);
			$config = new ConfigService('forms', $get(IConfig::class), $get(IAppConfig::class), $get(IGroupManager::class), $this->session);
			return ['form' => $form, 'access' => $form->getAccess(), 'shares' => $service->getShares($id),
				'archived' => $service->isFormArchived($form), 'config' => $config, 'graph' => $graph, 'get' => $get];
		});
	}

	/**
	 * @param array<string,mixed> $state Owner-authorized native graph from the confirmed plan.
	 * @param array<string,mixed> $change Admitted technical ACL or instance access change.
	 * @return DataResponse Native response from creating or changing one direct ACL, removing it or changing instance access.
	 */
	public function apply(array $state, array $change): DataResponse {
		$get = $state['get'];
		$graph = $state['graph'];
		$id = $state['form']->getId();
		if (isset($change['access'])) {
			$native = CreateNativeArguments::submission($graph['version'], $get, $this->session, $graph['service']);
			$args = CreateNativeArguments::controller($graph['version'], $get, $this->session, $graph, $state['config'],
				new SubmissionService(...$native), $native);
			return (new ApiController(...$args))->updateForm($id, ['access' => $change['access']]);
		}
		$controller = $this->controller($state, $get(LoggerInterface::class));
		return match (true) {
			$change['before'] === null => $controller->newShare($id, $change['after']['shareType'], $change['after']['shareWith'], $change['after']['permissions']),
			$change['after'] === null => $controller->deleteShare($id, $change['before']['id']),
			default => $controller->updateShare($id, $change['before']['id'], ['permissions' => $change['after']['permissions']]),
		};
	}

	/**
	 * @param array<string,mixed> $state Owner-authorized native state.
	 * @param int|null $shareId Existing public share ID for revocation, or null to create.
	 * @return DataResponse Native response with a credential only on creation.
	 */
	public function applyLink(array $state, ?int $shareId): DataResponse {
		$id = $state['form']->getId();
		$controller = $this->controller($state, new NullLogger());
		return $shareId === null
			? $controller->newShare($id, IShare::TYPE_LINK, '', [Constants::PERMISSION_SUBMIT])
			: $controller->deleteShare($id, $shareId);
	}

	/**
	 * @param array<string,mixed> $state Owner-authorized actor and native collaborators.
	 * @param LoggerInterface $logger Controller logger, silenced for credential operations.
	 * @return ShareApiController Exact pinned native controller.
	 */
	private function controller(array $state, LoggerInterface $logger): ShareApiController {
		$get = $state['get'];
		$graph = $state['graph'];
		return new ShareApiController('forms', $get(IRequest::class), $graph['mapper'], $get(ShareMapper::class),
			$state['config'], $graph['service'], $get(IGroupManager::class), $logger, $get(IUserManager::class),
			$get(ISecureRandom::class), $get(CirclesService::class), $get(UploadedFilesShareService::class));
	}
}
