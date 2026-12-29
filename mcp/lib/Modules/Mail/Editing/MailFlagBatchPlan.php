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
use OCA\Mcp\Modules\Mail\Locating\{MailCacheGeneration, MailMessageLocator};
use OCA\Mcp\Modules\Mail\{MailModule, MailUnavailableException};
use OCA\Mcp\Modules\Mail\Presentation\{MailFlagBatchMessages, MailFlagMessages, MailMessageRows, MailMessages, MailRows};
use OCA\Mcp\Platform\FileAccess\CommonMessages;

/**
 * Checks a whole list of messages from the Mail cache, without contacting the mail server, and signs it.
 *
 * As in {@see MailFlagPlan}, whatever identifies a message beyond its ids is shown only to a user who may read mail. The
 * state covers the ordered ids, the account, the folder, its UID generation, the asked flags and what the plan showed of
 * each message: which flags change and which are already so. A message whose cached flags changed since needs a new plan.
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
	 */
	public function __construct(private MailMessageLocator $locator, private MailFlagBatchState $states, private GrantPolicy $grants, private MailMessageRows $rows) {
	}

	/**
	 * @param string $userId authenticated user UID
	 * @param MailFlagBatchRequest $request the list
	 * @param bool $changed whether it replaces the approved plan: a warning says so first
	 * @return array<string, mixed> signed plan
	 * @throws ToolFailure when one message cannot be in the list, naming its position
	 */
	public function plan(string $userId, MailFlagBatchRequest $request, bool $changed = false): array {
		$found = $this->found($userId, $request, false);
		$folder = $this->folder($userId, $found, $request);
		$first = $found[0];
		$target = ['accountId' => $folder->accountId, 'mailboxId' => $folder->mailboxId]
			+ ($folder->named ? ['account' => MailRows::text((string)$first['account']->getEmail()), 'folder' => MailRows::text((string)$first['mailbox']->getName())] : []);
		$items = array_map(fn (array $one): array => $this->item($one, $folder, $request), $found);
		return [
			'action' => MailFlagBatchRequest::TOOL,
			'effect' => MailFlagBatchMessages::effect(count($items), $request->flags->wanted),
			'target' => $target,
		] + BatchPlan::fields($items) + [
			'notes' => [BatchMessages::notAtomic(), MailFlagBatchMessages::limit()],
			'message' => array_filter(array_column($items, 'changes')) === [] ? MailFlagMessages::alreadySet() : CommonMessages::planNothingChanged(),
			PlanState::ARGUMENT => $folder->state,
		] + ($folder->named ? ['untrustedMailData' => true, 'notice' => MailMessages::UNTRUSTED_NOTICE] : [])
			+ ($changed ? ['warnings' => [['message' => MailFlagBatchMessages::planChanged()]]] : []);
	}

	/**
	 * What a confirmed call may touch. A message that is gone since the plan keeps its place in the list, for its own
	 * failure; the plan never accepted one that was not there.
	 *
	 * @param string $userId authenticated user UID
	 * @param MailFlagBatchRequest $request the list
	 * @param string $state the state the call carries
	 * @return MailFlagBatchFolder the folder and the state its confirmation must carry
	 * @throws ToolFailure when no message is left or one belongs to another folder
	 */
	public function approved(string $userId, MailFlagBatchRequest $request, string $state): MailFlagBatchFolder {
		return $this->folder($userId, $this->found($userId, $request, true), $request, $state);
	}

	/**
	 * @param string $userId authenticated user UID
	 * @param MailFlagBatchRequest $request the list
	 * @param bool $approved whether a missing message keeps its place, as null
	 * @return non-empty-list<array{message:object, mailbox:object, account:object}|null> the messages, in request order
	 */
	private function found(string $userId, MailFlagBatchRequest $request, bool $approved): array {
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
	 * @param string $approved the state a confirmed call carries, empty for a plan
	 * @return MailFlagBatchFolder their folder, signed with the list
	 * @throws ToolFailure when Mail has not synchronized the folder, so its UIDs cannot be trusted
	 */
	private function folder(string $userId, array $found, MailFlagBatchRequest $request, string $approved = ''): MailFlagBatchFolder {
		$one = array_values(array_filter($found))[0];
		$generation = MailCacheGeneration::of($one['mailbox']);
		if ($generation === null) {
			throw new ToolFailure(MailFlagBatchMessages::refusal(MailFlagBatchMessages::folderChanged()));
		}
		$account = (int)$one['account']->getId();
		$mailbox = (int)$one['mailbox']->getId();
		$named = $this->grants->granted($userId, MailModule::MODULE, 'read');
		$labels = array_map(static fn (int $id, ?array $entry): string => $named && $entry !== null
			? self::subject($entry['message']) : (string)$id, $request->ids, $found);
		$state = $this->states->of($userId, ['messages' => $request->ids, 'mailbox' => $mailbox, 'account' => $account,
			'generation' => $generation, 'wanted' => $request->flags->wanted],
			array_map(static fn (?array $entry): ?object => $entry['message'] ?? null, $found), $request->flags, $approved);
		return new MailFlagBatchFolder($account, $mailbox, $generation, $state, $labels, $named);
	}

	/**
	 * @param array{message:object, mailbox:object, account:object} $one a message of the list
	 * @param MailFlagBatchFolder $folder its folder
	 * @param MailFlagBatchRequest $request the list
	 * @return array<string, mixed> what the plan shows of it
	 */
	private function item(array $one, MailFlagBatchFolder $folder, MailFlagBatchRequest $request): array {
		$item = ['messageId' => (int)$one['message']->getId()];
		if ($folder->named) {
			$summary = $this->rows->summary($one['message'], $folder->accountId);
			$item += ['subject' => $summary['subject'], 'from' => $summary['from']['addresses'][0] ?? null, 'date' => $summary['date']];
		}
		return $item + MailFlagPlan::effect($one['message'], $request->flags);
	}

	/** @param object $message OCA\Mail\Db\Message @return string its subject, or a dash when it has none */
	private static function subject(object $message): string {
		$subject = MailRows::text((string)$message->getSubject());
		return $subject === '' ? '—' : $subject;
	}
}
