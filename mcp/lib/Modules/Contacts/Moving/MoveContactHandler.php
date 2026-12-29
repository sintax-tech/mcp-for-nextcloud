<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Moving;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\WriteGate;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Contacts\Backup\ContactBackup;
use OCA\Mcp\Modules\Contacts\Cards\ContactCard;
use OCA\Mcp\Modules\Contacts\Locating\AddressBook;
use OCA\Mcp\Modules\Contacts\Locating\ContactAccess;
use OCA\Mcp\Modules\Contacts\Locating\ContactStore;
use OCA\Mcp\Modules\Contacts\Writing\ContactDav;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use Throwable;

/**
 * Moves one contact: backup, create in the destination, check the copy, and only then remove the original.
 *
 * Every step runs once. A failure before the copy exists leaves the contact where it was; after it, {@see MoveOutcome}
 * says where the contact is, or that it could not be confirmed. Nothing is retried or undone.
 */
final class MoveContactHandler {
	/**
	 * @param ContactMove $moves the checks shared with the plan
	 * @param ContactAccess $access address books and contacts, read again before the removal
	 * @param ContactStore $store read-only storage port, for the read-backs
	 * @param ContactDav $dav native conditional CardDAV writer
	 * @param ContactBackup $backup mandatory contact copy
	 * @param ContactCard $cards vCard parser
	 * @param CopiedCard $copies comparison of the copy with the original
	 */
	public function __construct(
		private ContactMove $moves,
		private ContactAccess $access,
		private ContactStore $store,
		private ContactDav $dav,
		private ContactBackup $backup,
		private ContactCard $cards,
		private CopiedCard $copies,
	) {}

	/**
	 * @param string $userId authenticated user UID
	 * @param array<string, mixed> $arguments validated tool arguments and explicit confirmations
	 * @return array{content:list<array{type:string, text:string}>, isError?:bool} the plan without confirm, else the receipt
	 * @throws ToolFailure when access, the ETag, a shared address book, the backup or the destination refuses the move; the
	 *     contact is still only in the source
	 * @throws Throwable when the native creation fails without leaving a copy
	 */
	public function handle(string $userId, array $arguments): array {
		$prepared = $this->moves->prepare($userId, $arguments);
		if (!WriteGate::confirmed($arguments)) {
			return ToolResult::json($prepared['plan']);
		}
		if ($prepared['plan']['shared'] !== [] && ($arguments['confirm_shared'] ?? false) !== true) {
			throw new ToolFailure(Translator::t('Confirm the change to the shared collection with confirm_shared=true.'));
		}
		$before = $prepared['plan']['before'];
		$backupPath = $this->backup->save($userId, $prepared['source']->name, $before['name'] ?: $before['uid'], $prepared['row']['data']);
		// The copy exists by now, so not even a refusal leaves nothing behind.
		return UncertainWriteFailure::after(fn (): array => $this->move($userId, $arguments, $prepared, $backupPath));
	}

	/**
	 * @param string $userId authenticated user UID
	 * @param array<string, mixed> $arguments validated tool arguments and explicit confirmations
	 * @param array<string, mixed> $prepared what the plan found
	 * @param string $backupPath verified copy of the contact
	 * @return array{content:list<array{type:string, text:string}>, isError?:bool} the receipt
	 * @throws ToolFailure when the address books or the contact changed after the plan, or the destination refuses it
	 */
	private function move(string $userId, array $arguments, array $prepared, string $backupPath): array {
		// The backup takes time: both address books and the contact must still be the ones the plan showed.
		$current = $this->moves->prepare($userId, ['etag' => $prepared['row']['etag']] + $arguments);
		if (!$this->same($prepared['source'], $current['source']) || !$this->same($prepared['target'], $current['target'])) {
			throw new ToolFailure(CommonMessages::conflict());
		}
		[$outcome, $copy] = $this->createInTarget($userId, $current['target'], $current['row']);
		$outcome ??= $this->remove($userId, $current['source'], $current['row'], $arguments['addressbook']);

		return ToolResult::json(($copy === null ? [] : $this->display($copy['data']))
			+ ContactMoveReceipt::of($outcome, $current['source'], $current['target'], $current['row']['uri'], $copy['etag'] ?? null, $backupPath));
	}

	/**
	 * Creates the contact in the destination, byte for byte, and reads it back. A server error may come after the contact was
	 * stored, so it is never reported as a refusal: the receipt says what is uncertain and where the backup is.
	 *
	 * @param string $userId authenticated user UID
	 * @param AddressBook $target destination address book
	 * @param array{uri:string, etag:string, data:string} $row original contact
	 * @return array{0:MoveOutcome|null, 1:array{uri:string, etag:string, data:string}|null} the outcome when the move stops
	 *     here, or null to go on, and the copy when it was read
	 * @throws Throwable when the creation was refused or certainly left nothing in the destination
	 */
	private function createInTarget(string $userId, AddressBook $target, array $row): array {
		$failure = null;
		try {
			$this->dav->put($userId, $target->uri, $row['uri'], $row['data']);
		} catch (ToolFailure $refused) {
			if ($refused->getCode() >= 500 || !$this->absent($target, $row['uri'])) {
				return [MoveOutcome::Uncertain, null];
			}
			throw $refused;
		} catch (Throwable $error) {
			$failure = $error;
		}
		try {
			$copy = $this->store->card($target->id, $row['uri']);
		} catch (Throwable) {
			return [MoveOutcome::Uncertain, null];
		}
		if ($copy === null) {
			// After an error this proves nothing was created. After a success it contradicts the server, so nothing is certain.
			return $failure === null ? [MoveOutcome::Uncertain, null] : throw $failure;
		}
		if (!$this->copies->matches($row['data'], $copy['data'])) {
			return [MoveOutcome::CopyDiffers, $copy];
		}
		return [$failure === null ? null : MoveOutcome::SourceNotRemoved, $copy];
	}

	/**
	 * @param AddressBook $target destination address book
	 * @param string $uri contact object URI
	 * @return bool whether the destination was read and has no such contact
	 */
	private function absent(AddressBook $target, string $uri): bool {
		try {
			return $this->store->card($target->id, $uri) === null;
		} catch (Throwable) {
			return false;
		}
	}

	/**
	 * Removes the original, after checking the access and the ETag again.
	 *
	 * @param string $userId authenticated user UID
	 * @param AddressBook $source source address book
	 * @param array{uri:string, etag:string, data:string} $row original contact
	 * @param string $path source path sent by the call
	 * @return MoveOutcome where the contact is after the only attempt
	 */
	private function remove(string $userId, AddressBook $source, array $row, string $path): MoveOutcome {
		try {
			if ($this->same($source, $this->access->resolve($userId, $path, true))) {
				$this->dav->delete($userId, $source->uri, $row['uri'], $row['etag']);
				return MoveOutcome::Moved;
			}
		} catch (Throwable) {
			// The read below decides: an error after the native removal is still a removal.
		}
		try {
			return $this->store->card($source->id, $row['uri']) === null ? MoveOutcome::Moved : MoveOutcome::SourceNotRemoved;
		} catch (Throwable) {
			return MoveOutcome::Uncertain;
		}
	}

	/**
	 * @param string $data vCard read from the destination
	 * @return array<string, mixed> its fields for the receipt, or none when a different card cannot be read
	 */
	private function display(string $data): array {
		try {
			return $this->cards->displayItem($this->cards->parse($data));
		} catch (ToolFailure) {
			return [];
		}
	}

	/**
	 * @param AddressBook $planned address book the plan showed
	 * @param AddressBook $current address book at that path now
	 * @return bool whether it is the same collection of the same owner
	 */
	private function same(AddressBook $planned, AddressBook $current): bool {
		return $planned->id === $current->id && $planned->ownerPrincipal === $current->ownerPrincipal;
	}
}
