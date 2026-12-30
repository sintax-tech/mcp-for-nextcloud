<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Moving;

use OCA\Mcp\Modules\Mail\Integration\MailMoveCache;

use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Mail\MailLinks;
use OCA\Mcp\Modules\Mail\Locating\MailMessageLocator;
use OCA\Mcp\Modules\Mail\Integration\MailServices;
use OCA\Mcp\Modules\Mail\MailUnavailableException;
use OCA\Mcp\Modules\Mail\Moving\MailMoveDestination;
use OCA\Mcp\Modules\Mail\Presentation\MailMoveMessages;
use OCA\Mcp\Modules\Mail\Moving\MailMovePlan;
use OCA\Mcp\Modules\Mail\Integration\MailMoveStore;
use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCP\EventDispatcher\IEventDispatcher;

/**
 * Backs `mail_move_message`: one message of the user to another folder of the same account.
 *
 * A call without `confirm` gets the plan ({@see MailMovePlan}), from the Mail app's cache, without contacting the mail
 * server. A confirmed call resolves the message and the destination again through the user's own accounts
 * ({@see MailMessageLocator}, {@see MailMoveDestination}), requires the `plan_state` of the plan and answers with the new
 * plan when the cached message, the destination or the arguments are not the approved ones ({@see PlanChanged}). A
 * destination that is the message's own folder moves nothing and contacts no server. Otherwise the message is moved only
 * while the server holds it ({@see MailMoveStore}) and the Mail app is told the source message is gone, as its own move
 * does (OCA\Mail\Events\MessageDeletedEvent, which takes the account, the folder and the UID in every supported release),
 * so Mail 5 drops the source row and learns the destination at its next sync. Mail 6 updates the cache through its
 * mapper when COPYUID identifies the destination. Otherwise it syncs the source and any previously synced destination
 * and reports when the destination still needs sync. After a move that
 * succeeded, a repeated confirmed call is refused: the cache no longer has the source message, or, when the cache could
 * not follow, the server no longer has it at that UID. After an uncertain move there is no such protection (a copy may
 * have been made while the original stayed, and the plan still holds): the answer tells the user to look in both
 * folders and not to repeat, and nothing is retried automatically.
 */
final class MoveMessageHandler {
	/** MCP tool name this handler serves. */
	public const TOOL = MailMovePlan::TOOL;

	/** @param MoveMessageContext $context Per-call collaborators. @param MailMoveCache|null $cache Native cache reconciliation. */
	public function __construct(private MoveMessageContext $context, private ?MailMoveCache $cache = null) {}



	/**
	 * The confirmed move.
	 *
	 * @param array<string, mixed> $arguments validated tool arguments: message_id, mailbox_id, plan_state
	 * @param string $userId authenticated user UID
	 * @return array{content:list<array{type:string, text:string}>} MCP result
	 * @throws ArgumentValidationException when plan_state is missing
	 * @throws PlanChanged when the message, the destination or the arguments are not the ones of the approved plan
	 * @throws ToolFailure when the message or the folder is not the user's, cannot be used, changed on the server, the
	 *     server could not be read, or the move has no known outcome
	 * @throws MailUnavailableException when Mail is not available for the user
	 */
	public function handle(array $arguments, string $userId): array {
		[$locator, $destinations, $plans, $store, $links, $events, $services] = $this->context->forUser($userId);
		PlanState::require($arguments);
		$found = $locator->locate($userId, (int)$arguments['message_id']);
		$destination = $destinations->resolve($userId, $found, (int)$arguments['mailbox_id']);
		if (!PlanState::matches($plans->state($userId, $found, $destination), $arguments)) {
			throw new PlanChanged($plans->plan($userId, $found, $destination, true));
		}
		$answer = [
			'messageId' => (int)$found['message']->getId(),
			'fromMailboxId' => (int)$found['mailbox']->getId(),
			'toMailboxId' => (int)$destination['mailbox']->getId(),
			'toUrl' => $links->mailbox((int)$destination['mailbox']->getId()),
		];
		if ($destination['kind'] === MailMoveDestination::SAME) {
			return ToolResult::json($answer + ['moved' => false, 'changed' => false, 'notes' => [MailMoveMessages::alreadyThere()]]);
		}
		$eventClass = $services->deleteEventClass($userId);
		$newUid = $store->move($userId, $found['account'], $found['mailbox'], $found['message'], $destination['mailbox']);
		$notes = [];
		try {
			if ($this->cache?->reconcile($userId, $found['account'], $found['mailbox'], $found['message'], $destination['mailbox'], $newUid) === false) {
				$notes[] = MailMoveMessages::cacheBehind();
			}
		} catch (\Throwable) {
			$notes[] = MailMoveMessages::cacheBehind();
		}
		try {
			$events->dispatchTyped(new $eventClass($found['account'], $found['mailbox'], (int)$found['message']->getUid()));
		} catch (\Throwable) {
			// The server already moved the message; the Mail app catches its cache up at its next synchronization.
			$notes = [MailMoveMessages::cacheBehind()];
		}
		return ToolResult::json($answer + ['moved' => true, 'newUid' => $newUid] + ($notes === [] ? [] : ['notes' => $notes]));
	}
}
