<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Integration;

use Closure;
use OCA\Mcp\Access\Grants\FormsAvailability;
use OCA\Mcp\Modules\Forms\FormsVersionProfiles;
use OCA\Mcp\Mcp\Tools\CapabilityProbe;
use OCA\Mcp\Platform\Compat\AppEnablement;
use OCP\App\IAppManager;
use OCP\Util;
use Psr\Log\LoggerInterface;

/**
 * Installation-wide probe of the native Forms structure API (questions/options add, reorder, delete and type change).
 *
 * It reads only the app version, the Nextcloud major and class/method/constant existence, without building any Forms
 * service, touching the database, the network or a session. Exceptions are turned into false by the CapabilityRegistry.
 */
final class StructureCapabilities implements CapabilityProbe, FormsAvailability {
	/** Capability key the seven structure tools require. */
	public const KEY = 'forms.native_structure_api';
	/** Native form-level settings surface. */
	public const SETTINGS = 'forms.native_settings_api';
	public const SHARE = 'forms.native_share_api';
	public const LINK = 'forms.native_public_link_api';
	public const CLONE_FORM = 'forms.native_clone_form';
	public const CLONE_QUESTION = 'forms.native_clone_question';
	private const CLONE_MEMBERS = [
		'OCA\\Forms\\Service\\FormsService' => ['getFormIfAllowed', 'getQuestions', 'getShares', 'getPermissions', 'isFormArchived'],
		'OCA\\Forms\\Service\\ConfigService' => ['getAllowConfirmationEmail'],
		'OCA\\Forms\\Db\\Form' => ['read'],
	];
	public const DELETE = 'forms.native_delete_form';
	private const DELETE_MEMBERS = [
		'OCA\\Forms\\Service\\FormsService' => ['getFormIfAllowed', 'getShares', 'deleteForm'],
		'OCA\\Forms\\Service\\UploadedFilesShareService' => ['removeAllForForm'],
		'OCA\\Forms\\Db\\FormMapper' => ['findById', 'deleteForm'],
		'OCA\\Forms\\Db\\Form' => ['read'],
		'OCA\\Forms\\Db\\QuestionMapper' => ['findByForm'],
		'OCA\\Forms\\Db\\OptionMapper' => ['findByQuestions'],
		'OCA\\Forms\\Db\\UploadedFileMapper' => ['findByFormId'],
		'OCA\\Forms\\Db\\SubmissionMapper' => ['countSubmissions'],
		'OCA\\Forms\\Helper\\FilePathHelper' => ['getFormsFolder'],
	];
	public const ANALYSIS = 'forms.native_results_analysis';
	private const ANALYSIS_PINS = ['5.4.6', '5.5.2'];
	private const ANALYSIS_MEMBERS = [
		'OCA\\Forms\\Service\\FormsService' => ['getFormIfAllowed', 'getPermissions'],
		'OCA\\Forms\\Service\\SubmissionService' => ['getSubmissionsData'],
		'OCA\\Forms\\Db\\SubmissionMapper' => ['findByForm'],
		'OCA\\Forms\\Db\\AnswerMapper' => ['findBySubmission', 'findBySubmissions'],
		'OCA\\Forms\\Db\\QuestionMapper' => ['findByForm'],
		'OCA\\Forms\\Db\\OptionMapper' => ['findByQuestion'],
	];
	public const SHARE_VERSION = '5.5.2';
	private const SHARE_MEMBERS = [
		'OCA\\Forms\\Controller\\ShareApiController' => ['__construct', 'newShare', 'updateShare', 'deleteShare'],
		'OCA\\Forms\\Service\\ConfigService' => ['getAllowPermitAll', 'getAllowShowToAll'],
		'OCA\\Forms\\Service\\CirclesService' => ['getVisibleCircle'],
		'OCA\\Forms\\Service\\UploadedFilesShareService' => ['addForCollaborator', 'removeForCollaborator'],
		'OCA\\Forms\\Db\\Form' => ['getAccess'],
	];
	private const SETTINGS_MEMBERS = [
		'OCA\\Forms\\Controller\\ApiController' => ['__construct', 'updateForm'],
		'OCA\\Forms\\Service\\FormsService' => ['getFormIfAllowed', 'isFormArchived', 'getPermissions', 'getShares', 'getQuestion'],
		'OCA\\Forms\\Service\\ConfigService' => ['__construct', 'getAllowConfirmationEmail', 'getAllowPublicLink'],
		'OCA\\Forms\\Service\\SubmissionService' => ['__construct'],
		'OCA\\Forms\\Service\\ConfirmationEmailService' => ['validateRecipientQuestionId'],
		'OCA\\Forms\\Db\\SubmissionMapper' => ['countSubmissions'],
	];
	private const UPLOAD_MEMBERS = [
		'OCA\\Forms\\Helper\\FilePathHelper' => ['getAllFormFoldersById', 'getFormsFolder', 'getFormUploadedFilesFolderPath'],
	];
	/** Native members the structure flow calls, by class. */
	private const MEMBERS = [
		'OCA\\Forms\\Controller\\ApiController' => ['newQuestion', 'reorderQuestions', 'newOption', 'reorderOptions', 'deleteQuestion', 'deleteOption', 'updateQuestion'],
		'OCA\\Forms\\Service\\FormsService' => ['getFormIfAllowed', 'isFormArchived', 'areExtraSettingsValid'],
	];

	private ?Closure $nativeProbe;

	/**
	 * @param IAppManager $apps app manager, for the version and the enablement
	 * @param LoggerInterface $logger compatibility warning logger
	 * @param int|null $nextcloudMajor Nextcloud major, read from the server when null
	 * @param callable|null $nativeProbe test seam: fn(string $class, string $member): bool
	 */
	public function __construct(private IAppManager $apps, private LoggerInterface $logger, private ?int $nextcloudMajor = null, ?callable $nativeProbe = null) {
		$this->nativeProbe = $nativeProbe === null ? null : Closure::fromCallable($nativeProbe);
	}

	/** {@inheritDoc} */
	public function capabilityReason(): ?array {
		$operations = ['create', 'edit', 'settings', 'share', 'link', 'delete'];
		try {
			if (!AppEnablement::forAnyone($this->apps, 'forms')) {
				return null;
			}
			$version = (string)$this->apps->getAppVersion('forms');
			$major = $this->serverMajor();
			if ($version === '') {
				return null;
			}
			if (FormsVersionProfiles::supportsServer($version, $major)) {
				$analysis = $this->analysisReason($version) + $this->cloneReason($version);
				$missing = [];
				if (FormsVersionProfiles::supportsDeletion($version) && !$this->hasMembers(self::DELETE_MEMBERS)) {
					$missing[] = 'delete';
				}
				if (!$this->matchesNativeShape()) {
					$missing[] = 'edit';
				}
				if (!$this->matchesSettingsShape($version)) {
					$missing[] = 'settings';
				}
				if ($version === self::SHARE_VERSION && !$this->matchesShareShape($version)) {
					array_push($missing, 'share', 'link');
				}
				if ($missing !== []) {
					if ($version !== self::SHARE_VERSION) {
						array_push($missing, 'share', 'link', 'delete');
					}
					return $this->unknownReason($missing) + $analysis;
				}
				return $version === self::SHARE_VERSION ? ($analysis === [] ? null : $analysis + ['code' => 'forms_capability_unknown', 'operations' => []]) : [
					'code' => 'forms_version', 'version' => $version, 'supportedVersions' => [self::SHARE_VERSION], 'operations' => ['share', 'link', 'delete'],
				] + $analysis;
			}
			return [
				'code' => 'forms_version',
				'version' => $version,
				'supportedVersions' => array_values(array_filter(
					array_keys(FormsVersionProfiles::PROFILES),
					static fn (string $pin): bool => FormsVersionProfiles::supportsServer($pin, $major),
				)),
				'operations' => $operations,
			];
		} catch (\Throwable $error) {
			return $this->unknownReason($operations, $error);
		}
	}

	/**
	 * @param list<string> $operations affected Forms operations
	 * @param \Throwable|null $error failure while checking the installation
	 * @return array{code:string,operations:list<string>} inspector reason
	 */
	private function unknownReason(array $operations, ?\Throwable $error = null): array {
		$context = ['operations' => $operations];
		if ($error !== null) {
			$context['exception'] = $error;
		}
		$this->logger->warning('The Forms app compatibility could not be confirmed.', $context);
		return ['code' => 'forms_capability_unknown', 'operations' => $operations];
	}

	/**
	 * @param string $version Installed profile.
	 * @return array Tool-specific reasons leave legacy Forms results reads available.
	 */
	private function analysisReason(string $version): array {
		$tools = ['forms_summarize_submissions', 'forms_export_submissions'];
		if (!in_array($version, self::ANALYSIS_PINS, true)) {
			return ['tools' => $tools, 'toolReason' => 'forms_analysis_version'];
		}
		if (!$this->hasMembers(self::ANALYSIS_MEMBERS)) {
			$this->unknownReason([]);
			return ['tools' => $tools, 'toolReason' => 'forms_capability_unknown'];
		}
		return [];
	}

	/**
	 * @param string $version Installed Forms version.
	 * @param bool $form Whether to check the form-specific API.
	 * @return bool Whether the installed API can make and verify this clone.
	 */
	private function cloneAvailable(string $version, bool $form): bool {
		if (!FormsVersionProfiles::supportsCloning($version) || !$this->hasMembers(self::CLONE_MEMBERS)) {
			return false;
		}
		return $form
			? $this->hasMembers(['OCA\\Forms\\Controller\\ApiController' => ['__construct', 'newForm'],
				'OCA\\Forms\\Service\\ConfigService' => ['canCreateForms'], 'OCA\\Forms\\Service\\FormsService' => ['getForm']])
			: $this->hasMembers(['OCA\\Forms\\Controller\\ApiController' => ['__construct', 'newQuestion'],
				'OCA\\Forms\\Service\\FormsService' => ['obtainFormLock']]);
	}

	/**
	 * @param string $version Installed Forms profile.
	 * @return array Tool-only inspector reason, without blocking unrelated create or edit tools.
	 */
	private function cloneReason(string $version): array {
		$missing = [];
		foreach (['forms_clone_form' => true, 'forms_clone_question' => false] as $tool => $form) {
			if (!$this->cloneAvailable($version, $form)) {
				$missing[] = $tool;
			}
		}
		if ($missing === []) {
			return [];
		}
		$known = FormsVersionProfiles::supportsCloning($version);
		if ($known) {
			$this->unknownReason([]);
		}
		return ['also' => ['tools' => $missing, 'code' => $known ? 'forms_capability_unknown' : 'forms_clone_version']];
	}

	/** @return int Installed Nextcloud major. */
	private function serverMajor(): int {
		return $this->nextcloudMajor ?? (int)Util::getVersion()[0];
	}

	/** {@inheritDoc} */
	public function keys(): array {
		return [self::KEY, self::SETTINGS, self::SHARE, self::LINK, self::ANALYSIS, self::CLONE_FORM, self::CLONE_QUESTION, self::DELETE];
	}

	/** {@inheritDoc} */
	public function supports(string $key): bool {
		if (!in_array($key, $this->keys(), true)) {
			return false;
		}
		$version = (string)$this->apps->getAppVersion('forms');
		$major = $this->serverMajor();
		if (!FormsVersionProfiles::supportsServer($version, $major) || !AppEnablement::forAnyone($this->apps, 'forms')) {
			return false;
		}
		return match ($key) {
			self::ANALYSIS => in_array($version, self::ANALYSIS_PINS, true) && $this->hasMembers(self::ANALYSIS_MEMBERS),
			self::DELETE => FormsVersionProfiles::supportsDeletion($version) && $this->hasMembers(self::DELETE_MEMBERS),
			self::SETTINGS => $this->matchesSettingsShape($version),
			self::CLONE_FORM, self::CLONE_QUESTION => $this->cloneAvailable($version, $key === self::CLONE_FORM),
			self::SHARE, self::LINK => $version === self::SHARE_VERSION && $this->matchesShareShape($version),
			default => $this->matchesNativeShape(),
		};
	}

	/** @return bool Whether the installed app exposes every required structure member. */
	private function matchesNativeShape(): bool {
		return $this->hasMembers(self::MEMBERS + ['OCA\\Forms\\Constants' => ['ANSWER_TYPES']]);
	}

	/** @return bool Whether the installed release can update form settings and inspect its native upload folder. */
	private function matchesSettingsShape(string $version): bool {
		$uploads = FormsVersionProfiles::get($version)['titleFolderSync'];
		return $this->hasMembers(self::SETTINGS_MEMBERS + ($uploads ? self::UPLOAD_MEMBERS : []));
	}

	/** @return bool Whether the pinned sharing, configuration and linked folder APIs are all available. */
	private function matchesShareShape(string $version): bool {
		return $this->matchesSettingsShape($version) && $this->hasMembers(self::SHARE_MEMBERS);
	}

	/** @param array<string,list<string>> $surface Members of the requested native API. */
	private function hasMembers(array $surface): bool {
		$probe = $this->nativeProbe ?? static fn (string $class, string $member): bool => $member === 'ANSWER_TYPES'
			? defined($class . '::' . $member) : method_exists($class, $member);
		foreach ($surface as $class => $members) {
			foreach ($members as $member) {
				if (!$probe($class, $member)) {
					return false;
				}
			}
		}
		return true;
	}
}
