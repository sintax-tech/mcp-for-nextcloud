<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Editing;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Batch\{BatchMessages, BatchPlan};
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Integration\{MailFlagRefusal, MailFlagStore};
use OCA\Mcp\Modules\Mail\Locating\{MailCacheGeneration, MailMessageLocator};
use OCA\Mcp\Modules\Mail\{MailModule, MailUnavailableException};
use OCA\Mcp\Modules\Mail\Presentation\{MailFlagBatchMessages, MailFlagMessages, MailMessageRows, MailMessages, MailRows};
use OCA\Mcp\Platform\FileAccess\CommonMessages;

/**
 * Checks a whole list of messages in the Mail cache, reads their flags on the mail server and signs both.
 *
 * As in {@see MailFlagPlan}, whatever identifies a message beyond its ids is shown only to a user who may read mail. The
 * state covers the ordered ids, the account, the folder, its UID generation, the asked flags and what the plan showed of
 * each message: which flags change and which are already so. That state is the server's, not the one in the Mail cache, which
 * can miss what another mail app did; a server that does not tell it leaves it unknown. A message changed since needs a new plan.
 * Within one generation the Mail app gives a cached id to one message only, so an id needs nothing else to name it; the
 * server is asked again for its identity before the change. A message deleted after the approval does not undo the approval
 * of the others: only that item fails ({@see MailFlagBatchState}).
 */
final class MailFlagBatchPlan {
	/**
	 * @param MailMessageLocator $locator the user's own messages, within the MCP scope
	 * @param MailFlagBatchState $states signs what the plan shows
	 * @param GrantPolicy $grants who may read what
	 * @param MailMessageRows $rows shapes the cached message fields
	 * @param MailFlagStore $store reads the current flags on the mail server
	 */
	public function __construct(private MailMessageLocator $locator, private MailFlagBatchState $states, private GrantPolicy $grants, private MailMessageRows $rows, private MailFlagStore $store) {
	}

	/**
	 * Reads the messages on the mail server, on one connection that can change nothing, and plans the list.
	 *
	 * @param string $userId authenticated user UID
	 * @param MailFlagBatchRequest $request the list
	 * @param bool $changed whether it replaces the approved plan: a warning says so first
	 * @return array<string, mixed> signed plan
	 * @throws ToolFailure when the folder is another one there, or one message cannot be in the list, naming its position
	 */
	public function plan(string $userId, MailFlagBatchRequest $request, bool $changed = false): array {
		$found = $this->found($userId, $request, false);
		$folder = $this->folder($userId, $found, $request);
		try {
			$current = $this->store->read($userId, $found[0]['account'], $found[0]['mailbox'], array_column($found, 'message'));
		} catch (MailFlagRefusal $e) {
			throw new ToolFailure(MailFlagBatchMessages::refusal(MailFlagBatchMessages::folderChanged()), 0, $e);
		}
		return $this->of($userId, $found, $folder, $request, $current, $changed);
	}

	/**
	 * The plan of messages already read on the server, which is not asked again.
	 *
	 * @param string $userId authenticated user UID
	 * @param non-empty-list<array{message:object, mailbox:object, account:object}|null> $found the messages, null for one that is gone
	 * @param MailFlagBatchFolder $folder their folder
	 * @param MailFlagBatchRequest $request the list
	 * @param non-empty-list<array<string, bool|null>|MailFlagRefusal|null> $current what the server answered for each
	 * @param bool $changed whether it replaces the approved plan: a warning says so first
	 * @return array<string, mixed> signed plan
	 * @throws ToolFailure when a message is gone or replaced, naming its position
	 */
	public function of(string $userId, array $found, MailFlagBatchFolder $folder, MailFlagBatchRequest $request, array $current, bool $changed): array {
		foreach ($current as $index => $state) {
			if (!is_array($state)) {
				throw MailFlagBatchRequest::refused($index, $state?->getMessage() ?? MailMessages::messageNotFound());
			}
		}
		$known = !in_array(MailFlagRequest::UNKNOWN, $current, true);
		$first = $found[0];
		$target = ['accountId' => $folder->accountId, 'mailboxId' => $folder->mailboxId]
			+ ($folder->named ? ['account' => MailRows::text((string)$first['account']->getEmail()), 'folder' => MailRows::text((string)$first['mailbox']->getName())] : []);
		$items = array_map(fn (array $one, array $state): array => $this->item($one, $folder) + MailFlagPlan::effect($state, $request->flags), $found, $current);
		return [
			'action' => MailFlagBatchRequest::TOOL,
			'effect' => MailFlagBatchMessages::effect(count($items), $request->flags->wanted),
			'target' => $target,
		] + BatchPlan::fields($items) + [
			'notes' => [...($known ? [] : [MailFlagBatchMessages::stateUnknown()]), BatchMessages::notAtomic(), MailFlagBatchMessages::limit()],
			'message' => array_filter(array_column($items, 'changes')) === [] ? MailFlagMessages::alreadySet() : CommonMessages::planNothingChanged(),
			PlanState::ARGUMENT => $this->state($userId, $folder, $request, $current),
		] + ($folder->named ? ['untrustedMailData' => true, 'notice' => MailMessages::UNTRUSTED_NOTICE] : [])
			+ ($changed ? ['warnings' => [['message' => MailFlagBatchMessages::planChanged()]]] : []);
	}

	/**
	 * The plan state of the list with these messages. In a confirmed call, a message that is gone since the plan, or whose state
	 * the server does not tell now, is taken as approved and keeps its place, for its own outcome; no change is sent for it.
	 *
	 * @param string $userId authenticated user UID
	 * @param MailFlagBatchFolder $folder their folder
	 * @param MailFlagBatchRequest $request the list
	 * @param list<array<string, bool|null>|MailFlagRefusal|null> $current what the server answered for each message, null for one that is gone
	 * @param string $approved the state a confirmed call carries, empty for a plan
	 * @return string that same state while it still holds
	 */
	public function state(string $userId, MailFlagBatchFolder $folder, MailFlagBatchRequest $request, array $current, string $approved = ''): string {
		$known = array_map(static fn (array|MailFlagRefusal|null $state): ?array => is_array($state) && ($approved === '' || $state !== MailFlagRequest::UNKNOWN) ? $state : null, $current);
		return $this->states->of($userId, ['messages' => $request->ids, 'mailbox' => $folder->mailboxId, 'account' => $folder->accountId,
			'generation' => $folder->generation, 'wanted' => $request->flags->wanted], $known, $request->flags, $approved);
	}

	/**
	 * @param string $userId authenticated user UID
	 * @param MailFlagBatchRequest $request the list
	 * @param bool $approved whether a missing message keeps its place, as null
	 * @return non-empty-list<array{message:object, mailbox:object, account:object}|null> the messages, in request order
	 */
	public function found(string $userId, MailFlagBatchRequest $request, bool $approved): array {
		$found = [];
		$folder = null;
		foreach ($request->ids as $index => $id) {
			try {
				$one = $this->locator->locate($userId, $id);
			} catch (MailUnavailableException $e) {
				throw $e;
			} catch (ToolFailure $e) {
				if (!$approved) {
					throw MailFlagBatchRequest::refused($index, $e->getMessage());
				}
				$found[] = null;
				continue;
			}
			$folder ??= (int)$one['mailbox']->getId();
			if ((int)$one['mailbox']->getId() !== $folder) {
				throw MailFlagBatchRequest::refused($index, MailFlagBatchMessages::otherFolder());
			}
			$found[] = $one;
		}
		if ($folder === null) {
			throw MailFlagBatchRequest::refused(0, MailMessages::messageNotFound());
		}
		return $found;
	}

	/**
	 * @param string $userId authenticated user UID
	 * @param non-empty-list<array{message:object, mailbox:object, account:object}|null> $found the messages, at least one present
	 * @param MailFlagBatchRequest $request the list
	 * @return MailFlagBatchFolder their folder, and the name of each message
	 * @throws ToolFailure when Mail has not synchronized the folder, so its UIDs cannot be trusted
	 */
	public function folder(string $userId, array $found, MailFlagBatchRequest $request): MailFlagBatchFolder {
		$one = array_values(array_filter($found))[0];
		$generation = MailCacheGeneration::of($one['mailbox']);
		if ($generation === null) {
			throw new ToolFailure(MailFlagBatchMessages::refusal(MailFlagBatchMessages::folderChanged()));
		}
		$named = $this->grants->granted($userId, MailModule::MODULE, 'read');
		$labels = array_map(static fn (int $id, ?array $entry): string => $named && $entry !== null
			? self::subject($entry['message']) : (string)$id, $request->ids, $found);
		return new MailFlagBatchFolder((int)$one['account']->getId(), (int)$one['mailbox']->getId(), $generation, $labels, $named);
	}

	/** @param array{message:object, mailbox:object, account:object} $one a message of the list @param MailFlagBatchFolder $folder its folder @return array<string, mixed> what names it in the plan */
	private function item(array $one, MailFlagBatchFolder $folder): array {
		$item = ['messageId' => (int)$one['message']->getId()];
		if ($folder->named) {
			$summary = $this->rows->summary($one['message'], $folder->accountId);
			$item += ['subject' => $summary['subject'], 'from' => $summary['from']['addresses'][0] ?? null, 'date' => $summary['date']];
		}
		return $item;
	}

	/** @param object $message OCA\Mail\Db\Message @return string its subject, or a dash when it has none */
	private static function subject(object $message): string {
		$subject = MailRows::text((string)$message->getSubject());
		return $subject === '' ? '—' : $subject;
	}
}
