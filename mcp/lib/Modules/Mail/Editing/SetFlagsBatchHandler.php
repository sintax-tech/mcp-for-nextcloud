<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Editing;

use OCA\Mcp\Access\Grants\RenewedAdmission;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Batch\{BatchClock, BatchMessages};
use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState};
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, ToolResult, UncertainWriteFailure};
use OCA\Mcp\Modules\Mail\Integration\MailFlagRefusal;
use OCA\Mcp\Modules\Mail\Presentation\MailFlagBatchMessages;
use Psr\Log\LoggerInterface;

/**
 * Marks an approved list of messages of one folder, one after the other, on one IMAP client. A message that is gone, was
 * replaced or that the server left as it was fails alone, and one whose state the server does not tell is uncertain alone; anything about the folder, the server, the access or an
 * unconfirmed change ends the call, and the receipt says what was done. Before the first change the
 * state of the whole list is read on the server: if it is not the one the plan showed, nothing is written and a new plan
 * comes back, made of that same reading, with no second connection.
 */
final class SetFlagsBatchHandler {
	/**
	 * @param FlagMessageContext $context per-call collaborators, including the actor timezone
	 * @param RenewedAdmission $admission grant and scope, read again before each message
	 * @param BatchClock $clock time one call may use
	 * @param LoggerInterface $logger class and code of an unexpected failure, never its message
	 */
	public function __construct(private FlagMessageContext $context, private RenewedAdmission $admission, private BatchClock $clock, private LoggerInterface $logger) {
	}

	/**
	 * @param array<string, mixed> $arguments validated arguments
	 * @param string $userId authenticated user UID
	 * @return array<string, mixed> MCP batch receipt
	 * @throws PlanChanged when the list, the folder or the flags are not the approved ones
	 * @throws ToolFailure when the list is refused and nothing was changed
	 */
	public function handle(array $arguments, string $userId): array {
		$end = $this->clock->start();
		$request = MailFlagBatchRequest::of($arguments);
		PlanState::require($arguments);
		$plans = $this->context->plansOf($userId);
		$approved = (string)$arguments[PlanState::ARGUMENT];
		$found = $plans->found($userId, $request, true);
		$folder = $plans->folder($userId, $found, $request);
		/** @var callable(list<array<string, bool|null>|MailFlagRefusal|null>): bool $holds */
		$holds = fn (array $current): bool => PlanState::matches($plans->state($userId, $folder, $request, $current, $approved), $arguments);
		if (!$holds(array_fill(0, count($found), null))) {
			// Not a state of this list at all: nothing to compare with the server.
			throw new PlanChanged($plans->plan($userId, $request, true));
		}
		[$locator, , $store, $events, $services] = $this->context->forUser($userId);
		$outcome = new SetFlagsBatchOutcome($folder, $request->ids);
		$run = new SetFlagsBatchRun($this->admission, $locator, $store, $events, $services->flagEventClass($userId), $userId, $folder, $request, $outcome);
		$cause = null;
		$current = [];
		$same = true;
		try {
			$current = $run->begin($found);
			$same = $holds($current);
			foreach ($same ? array_keys($request->ids) : [] as $index) {
				$cause = $this->clock->allowsAnother($end) ? $run->mark($index) : new ToolFailure(BatchMessages::nothingInTime());
				if ($cause !== null) {
					break;
				}
			}
		} catch (\Throwable $failure) {
			$cause = $failure;
		} finally {
			$run->close();
		}
		if (!$same) {
			throw new PlanChanged($plans->of($userId, $found, $folder, $request, $current, true));
		}
		if ($cause !== null) {
			$reason = $this->reason($cause);
			if ($outcome->receipt->untouched()) {
				throw new ToolFailure(MailFlagBatchMessages::refusal($reason), 0, $cause);
			}
			$outcome->receipt->stop($reason);
		}
		$receipt = $outcome->toArray(!$run->mayName());
		return ToolResult::structured(ToolResult::encode($receipt), $receipt);
	}

	/** @param \Throwable $cause what ended the call @return string client-safe reason; an unexpected failure is logged without its message */
	private function reason(\Throwable $cause): string {
		if ($cause instanceof UncertainWriteFailure) {
			return MailFlagBatchMessages::stoppedUncertain();
		}
		if ($cause instanceof PolicyUnavailable) {
			return MailFlagBatchMessages::policyUnavailable();
		}
		if ($cause instanceof MailFlagRefusal) {
			return match ($cause->about) {
				MailFlagRefusal::FOLDER => MailFlagBatchMessages::folderChanged(),
				MailFlagRefusal::READ_ONLY => $cause->getMessage(),
				default => MailFlagBatchMessages::serverFailed(),
			};
		}
		if ($cause instanceof ToolFailure) {
			return $cause->getMessage() === BatchMessages::nothingInTime() ? BatchMessages::timeUp() : $cause->getMessage();
		}
		$this->logger->warning('Marking a list of mail messages stopped', ['app' => 'mcp', 'exception_class' => $cause::class, 'code' => $cause->getCode()]);
		return MailFlagBatchMessages::unexpected();
	}
}
