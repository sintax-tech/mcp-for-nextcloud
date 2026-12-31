<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Importing;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Confirmation\WriteGate;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Contacts\Backup\ContactBackup;
use OCA\Mcp\Modules\Contacts\Cards\ContactCard;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Platform\Text\VisibleText;
use Throwable;

/** Stores one imported vCard after its plan was confirmed: backup of the contact it replaces, one conditional write, read-back. */
final class ImportContactHandler {
	/**
	 * @param ContactImport $imports the checks shared with the plan
	 * @param ImportApproval $approval compares the confirmation with the plan
	 * @param ContactBackup $backup mandatory copy of the contact an import replaces
	 * @param ImportWrite $writes the native write
	 * @param ContactCard $cards vCard parser
	 * @param ImportLock $lock one import of a UID at a time
	 */
	public function __construct(
		private ContactImport $imports,
		private ImportApproval $approval,
		private ContactBackup $backup,
		private ImportWrite $writes,
		private ContactCard $cards,
		private ImportLock $lock,
	) {
	}

	/**
	 * @param string $userId authenticated user UID
	 * @param array<string, mixed> $arguments validated tool arguments and explicit confirmations
	 * @return array{content:list<array{type:string, text:string}>, isError?:bool} the plan without confirm, else the receipt
	 * @throws ToolFailure when access, the card, the ETag, a shared address book, the lock or the backup refuses the import
	 * @throws ArgumentValidationException when plan_state, or the ETag of an update, is missing
	 * @throws PlanChanged when the call does not repeat its plan; nothing was written
	 * @throws Throwable when the native write fails without changing anything
	 */
	public function handle(string $userId, array $arguments): array {
		$prepared = $this->imports->prepare($userId, $arguments);
		if (!WriteGate::confirmed($arguments)) {
			return ToolResult::json($prepared['plan']);
		}
		$this->approval->approve($prepared['plan'], $arguments);
		if ($prepared['plan']['shared'] !== [] && ($arguments['confirm_shared'] ?? false) !== true) {
			throw new ToolFailure(Translator::t('Confirm the change to the shared collection with confirm_shared=true.'));
		}
		$backupPath = null;
		if ($prepared['row'] !== null) {
			$before = $prepared['plan']['before'];
			// Before the lock, which other accounts may need: only the last check and the write hold it.
			$backupPath = $this->backup->save($userId, $prepared['book']->name, $before['name'] ?: $before['uid'], $prepared['row']['data']);
		}
		$store = fn (): array => $this->lock->run($prepared['card']->uid, fn (): array => $this->store($userId, $arguments, $backupPath));
		// Once there is a copy, not even a refusal leaves nothing behind.
		return $backupPath === null ? $store() : UncertainWriteFailure::after($store);
	}

	/**
	 * @param string $userId authenticated user UID
	 * @param array<string, mixed> $arguments validated arguments of the confirmed call
	 * @param string|null $backupPath copy of the contact an update replaces, made before the lock was held
	 * @return array{content:list<array{type:string, text:string}>, isError?:bool} the receipt
	 * @throws ToolFailure when the import is no longer the one approved
	 * @throws Throwable when the native write fails without changing anything
	 */
	private function store(string $userId, array $arguments, ?string $backupPath): array {
		// The backup takes time and another import may have ended meanwhile: the address book, the contact with its ETag and the
		// free UID must still be the ones the plan showed, or the copy is of an older contact.
		$prepared = $this->imports->prepare($userId, $arguments);
		if (!PlanState::matches($prepared['plan'][PlanState::ARGUMENT], $arguments)) {
			throw new ToolFailure(CommonMessages::conflict());
		}
		// The server decides between creating and updating by the URI alone. A new random one can never fall on a contact that
		// appeared after the plan, which the create grant does not cover and no backup was made of.
		$uri = $prepared['row']['uri'] ?? UidQuality::generate() . '.vcf';
		[$outcome, $stored] = $this->writes->run($userId, $prepared['book'], $uri, $prepared['card']->text, $prepared['row']);

		return ToolResult::json(($stored === null ? [] : $this->display($stored['data'])) + [
			'uri' => $uri,
			'etag' => $stored['etag'] ?? null,
			'addressbook' => $prepared['book']->path,
			'import' => $prepared['plan']['import'],
			'outcome' => $outcome->value,
			'message' => $outcome->message(VisibleText::markControls($prepared['book']->name)),
		] + ($backupPath === null ? [] : ['backupPath' => $backupPath]));
	}

	/**
	 * @param string $data vCard read back from the address book
	 * @return array<string, mixed> its fields for the receipt, or none when what the server stored cannot be read
	 */
	private function display(string $data): array {
		try {
			return $this->cards->displayItem($this->cards->parse($data), $data);
		} catch (ToolFailure) {
			return [];
		}
	}
}
