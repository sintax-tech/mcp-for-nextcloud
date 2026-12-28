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
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Contacts\Backup\ContactBackup;
use OCA\Mcp\Modules\Contacts\Cards\ContactCard;
use OCA\Mcp\Modules\Contacts\Locating\AddressBook;
use OCA\Mcp\Modules\Contacts\Locating\ContactAccess;
use OCA\Mcp\Modules\Contacts\Locating\ContactStore;
use OCA\Mcp\Modules\Contacts\Writing\ContactDav;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use RuntimeException;
use Throwable;

/**
 * Moves one contact: backup, create in the destination, check the copy, and only then remove the original.
 *
 * Every step runs once. A failure before the copy exists leaves the contact where it was; a failure after it leaves the
 * contact in both address books and says so. Nothing is retried or undone.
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
		// The backup takes time: both address books and the contact must still be the ones the plan showed.
		$current = $this->moves->prepare($userId, ['etag' => $prepared['row']['etag']] + $arguments);
		if (!$this->same($prepared['source'], $current['source']) || !$this->same($prepared['target'], $current['target'])) {
			throw new ToolFailure(CommonMessages::conflict());
		}
		$copy = $this->createInTarget($userId, $current['target'], $current['row']);
		$moved = $copy !== null && $this->removed($userId, $current['source'], $current['row'], $arguments['addressbook']);

		return ToolResult::json(($copy === null ? [] : $this->cards->displayItem($this->cards->parse($copy['data'])))
			+ ContactMoveReceipt::of($moved, $current['source'], $current['target'], $current['row']['uri'], $copy['etag'] ?? null, $backupPath));
	}

	/**
	 * Creates the contact in the destination, byte for byte, and reads it back.
	 *
	 * @param string $userId authenticated user UID
	 * @param AddressBook $target destination address book
	 * @param array{uri:string, etag:string, data:string} $row original contact
	 * @return array{uri:string, etag:string, data:string}|null the verified copy, or null when a copy exists but was not verified
	 * @throws Throwable when the creation was refused or left nothing in the destination
	 */
	private function createInTarget(string $userId, AddressBook $target, array $row): ?array {
		try {
			$this->dav->put($userId, $target->uri, $row['uri'], $row['data']);
		} catch (ToolFailure $refused) {
			throw $refused;
		} catch (Throwable $error) {
			if ($this->stored($target, $row['uri']) === null) {
				throw $error;
			}
			return null;
		}
		$copy = $this->stored($target, $row['uri']);
		if ($copy === null) {
			// Nothing proves a copy exists, so the original stays and the answer cannot claim both.
			throw new RuntimeException('The contact created by CardDAV could not be read back');
		}
		return $this->copies->matches($row['data'], $copy['data']) ? $copy : null;
	}

	/**
	 * Removes the original, after checking the access and the ETag again.
	 *
	 * @param string $userId authenticated user UID
	 * @param AddressBook $source source address book
	 * @param array{uri:string, etag:string, data:string} $row original contact
	 * @param string $path source path sent by the call
	 * @return bool whether the source no longer has the contact
	 */
	private function removed(string $userId, AddressBook $source, array $row, string $path): bool {
		try {
			if ($this->same($source, $this->access->resolve($userId, $path, true))) {
				$this->dav->delete($userId, $source->uri, $row['uri'], $row['etag']);
				return true;
			}
		} catch (Throwable) {
			// The read below decides: an error after the native removal is still a removal.
		}
		return $this->gone($source, $row['uri']);
	}

	/**
	 * @param AddressBook $source source address book
	 * @param string $uri contact object URI
	 * @return bool whether the contact is certainly no longer there; a failed read is not a proof
	 */
	private function gone(AddressBook $source, string $uri): bool {
		try {
			return $this->store->card($source->id, $uri) === null;
		} catch (Throwable) {
			return false;
		}
	}

	/**
	 * @param AddressBook $target destination address book
	 * @param string $uri contact object URI
	 * @return array{uri:string, etag:string, data:string}|null the stored copy, or null when none can be read
	 */
	private function stored(AddressBook $target, string $uri): ?array {
		try {
			return $this->store->card($target->id, $uri);
		} catch (Throwable) {
			return null;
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
