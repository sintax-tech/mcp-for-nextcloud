<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Integration;

use OCA\Mcp\Access\Guests\GuestRestrictions;
use OCA\Mcp\Access\Policy\PolicyResolver;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Forms\FormsVersionProfiles;
use OCA\Mcp\Modules\Forms\Presentation\SettingsMessages;
use OCA\Mcp\Modules\Forms\Settings\SettingsContext;
use OCP\IUserSession;

/** Builds fresh Forms settings collaborators for the authenticated actor. */
class SettingsNativeFactory {
	public function __construct(
		private IUserSession $session,
		private GuestRestrictions $guests,
		private PolicyResolver $policy,
		private FormsServices $forms,
	) {}

	/** @return SettingsContext Fresh, identity-proven native settings graph. */
	public function open(string $actor): SettingsContext {
		try {
			$canCount = $this->admit($actor);
			$read = $this->forms->open($actor);
			$version = $read['version'];
			$profile = FormsVersionProfiles::get($version);
			if ($profile === null) {
				throw new ToolFailure(SettingsMessages::refused());
			}
			$c = (new \OCP\AppFramework\App('forms'))->getContainer();
			$get = static fn (string $type): object => $c->get($type);
			$config = new \OCA\Forms\Service\ConfigService('forms', $get(\OCP\IConfig::class),
				$get(\OCP\AppFramework\Services\IAppConfig::class), $get(\OCP\IGroupManager::class), $this->session);
			$native = CreateNativeArguments::submission($version, $get, $this->session, $read['service']);
			$submission = new \OCA\Forms\Service\SubmissionService(...$native);
			$args = CreateNativeArguments::controller($version, $get, $this->session, $read, $config, $submission, $native);
			return new SettingsContext($version, new \OCA\Forms\Controller\ApiController(...$args), $config,
				$read['service'], $args['confirmationEmailService'], $native['submissionMapper'],
				$profile['titleFolderSync'] ? $get(\OCA\Forms\Helper\FilePathHelper::class) : null, $canCount);
		} catch (ToolFailure $error) {
			throw $error;
		} catch (\Throwable $error) {
			throw new ToolFailure(SettingsMessages::refused(), 0, $error);
		}
	}

	/** @return bool Whether the same fresh MCP policy permits counting results. */
	private function admit(string $actor): bool {
		if ($actor === '' || $this->session->getUser()?->getUID() !== $actor || !$this->guests->allowsApp($actor, 'forms')) {
			throw new ToolFailure(SettingsMessages::refused());
		}
		$policy = $this->policy->begin($actor, [], [], false);
		try {
			if ($policy->resolveEffective('forms', 'settings')->allowed !== true) {
				throw new ToolFailure(SettingsMessages::refused());
			}
			return $policy->resolveEffective('forms', 'results')->allowed === true;
		} finally {
			$policy->close();
		}
	}
}
