<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Forms\Integration;

use OCA\Forms\Constants;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Forms\Creation\UploadFolderPrecheck;
use OCA\Mcp\Modules\Forms\Editing\EditValues;
use OCA\Mcp\Modules\Forms\Presentation\SettingsMessages;
use OCA\Mcp\Modules\Forms\Settings\SettingsContext;
use OCA\Mcp\Modules\Forms\Settings\SettingsInput;
use OCP\Share\IShare;

/** Reads the current native settings and assesses the closed patch without mutating Forms or Files. */
class SettingsState {
	public function __construct(private StructureTarget $target, private UploadFolderPrecheck $uploads) {}

	/**
	 * @param array<string,mixed> $patch normalized native fields
	 * @return array<string,mixed> private settings snapshot, warnings and relevant upload identities
	 */
	public function read(SettingsContext $c, int $id, string $actor, array $patch, ?string $transition, bool $writable = true): array {
		$form = $this->target->formForService($c->service, $id);
		$native = $form->read();
		$known = array_intersect_key($native, array_flip([...array_values(SettingsInput::FIELDS), 'state']));
		$owner = $form->getOwnerId();
		$archived = $c->service->isFormArchived($form);
		$shares = $c->service->getShares($id);
		$permissions = $c->service->getPermissions($form);
		$after = array_replace($known, $patch);
		$changes = array_filter($patch, static fn (mixed $value, string $key): bool => ($known[$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH);
		$folder = null;
		$notes = [];
		$count = null;
		$recipientText = null;
		if ($writable) {
			if (StructureState::lockedByOther(['lockedBy' => $form->getLockedBy(), 'lockedUntil' => $form->getLockedUntil()], $actor)) {
				throw new ToolFailure(\OCA\Mcp\Modules\Forms\Presentation\StructureMessages::locked());
			}
			$this->validateState($archived, $actor === $owner, $transition);
			$this->validateDates($c->version, $patch, $after);
			if (array_intersect_key($patch, array_flip(['confirmationEmailEnabled', 'confirmationEmailQuestionId', 'confirmationEmailSubject', 'confirmationEmailBody']))) {
				$recipientText = $this->validateEmail($c, $form, $after, $patch);
				$enabled = (bool)($after['confirmationEmailEnabled'] ?? false);
				$notes[] = SettingsMessages::futureEmail($enabled);
				if ($enabled) {
					$notes[] = SettingsMessages::unverifiedRecipient();
				}
				if ($enabled && (empty($after['confirmationEmailSubject']) || empty($after['confirmationEmailBody']))) {
					$notes[] = SettingsMessages::emailDefaults();
				}
			}
			if (isset($changes['state']) || isset($changes['expires'])) {
				$notes[] = SettingsMessages::newResponses();
			}
			if ($archived && in_array($transition, ['close', 'reactivate'], true)) {
				$notes[] = SettingsMessages::reactivation();
			}
			if (($changes['opens'] ?? 0) > time()) {
				$notes[] = SettingsMessages::scheduledOpening();
			}
			if (($changes['submitMultiple'] ?? null) === false
				&& (version_compare($c->version, '5.5.1', '<') || $c->config->getAllowPublicLink())
				&& in_array(IShare::TYPE_LINK, array_column($shares, 'shareType'), true)) {
				$notes[] = SettingsMessages::publicLink();
			}
			if (array_key_exists('maxSubmissions', $changes) && $changes['maxSubmissions'] !== null) {
				if ($c->canCount && in_array(Constants::PERMISSION_RESULTS, $permissions, true)) {
					$count = $c->submissions->countSubmissions($id);
					if ($changes['maxSubmissions'] <= $count) {
						$notes[] = SettingsMessages::limitReached();
					}
				} else {
					$notes[] = SettingsMessages::noCount();
				}
			}
			if ($c->paths !== null && isset($changes['title'])) {
				$notes[] = SettingsMessages::rename();
			}
		}
		$title = $writable ? ($changes['title'] ?? null) : ($patch['title'] ?? null);
		if ($c->paths !== null && $title !== null) {
			$folder = $this->uploads->existing($c->paths, $form, $title);
		}
		// Native submissions also update this timestamp, independently of changes to settings.
		$lastUpdated = $native['lastUpdated'] ?? null;
		unset($native['lastUpdated']);
		return [
			'known' => EditValues::canonical($known), 'after' => EditValues::canonical($after), 'changes' => $changes, 'folder' => $folder, 'notes' => $notes, 'count' => $count, 'recipientText' => $recipientText,
			'lastUpdated' => $lastUpdated,
			'shared' => $actor !== $owner || $shares !== [] || ($form->getAccess()['permitAllUsers'] ?? false) === true,
			'fingerprint' => ['form' => $native, 'permissions' => $permissions, 'shares' => $shares, 'folder' => $folder, 'recipientText' => $recipientText],
		];
	}

	/** Rejects state transitions that the native owner or archived-form checks disallow. */
	private function validateState(bool $archived, bool $owner, ?string $transition): void {
		if (($archived || $transition === 'archive' || $transition === 'reactivate') && $transition !== null && !$owner) {
			throw new ToolFailure(SettingsMessages::owner());
		}
		if (($archived && !in_array($transition, ['archive', 'reactivate', 'close'], true)) || (!$archived && $transition === 'reactivate')) {
			throw new ToolFailure(SettingsMessages::archived());
		}
	}

	/** Validates the ordering after merging provided fields with the existing form dates. */
	private function validateDates(string $version, array $patch, array $after): void {
		if (isset($patch['opens']) && version_compare($version, '5.5.0', '<')) {
			throw new ToolFailure(SettingsMessages::opens());
		}
		if ((isset($patch['opens']) || isset($patch['expires'])) && ($after['opens'] ?? 0) !== 0
			&& ($after['expires'] ?? 0) !== 0 && $after['opens'] >= $after['expires']) {
			throw new ToolFailure(SettingsMessages::dates());
		}
	}

	/** Checks the effective email config and the native active question before taking an editing lock. */
	private function validateEmail(SettingsContext $c, object $form, array $after, array $patch): ?string {
		$recipient = $after['confirmationEmailQuestionId'] ?? null;
		try {
			if (($after['confirmationEmailEnabled'] ?? false) && (!$c->config->getAllowConfirmationEmail() || $recipient === null)) {
				throw new \InvalidArgumentException();
			}
			if ($recipient !== null && (($after['confirmationEmailEnabled'] ?? false) || array_key_exists('confirmationEmailQuestionId', $patch))) {
				$c->recipients->validateRecipientQuestionId($form, $recipient);
				$question = $c->service->getQuestion($recipient);
				if (($question['formId'] ?? null) !== $form->getId() || !is_string($question['text'] ?? null)) {
					throw new \InvalidArgumentException();
				}
				return $question['text'];
			}
		} catch (\InvalidArgumentException $error) {
			throw new ToolFailure(SettingsMessages::email(), 0, $error);
		}
		return null;
	}
}
