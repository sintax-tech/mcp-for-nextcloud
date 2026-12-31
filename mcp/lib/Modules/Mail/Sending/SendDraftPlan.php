<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Sending;

use OCA\Mcp\Platform\Text\VisibleText;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Locating\MailMessageLocator;
use OCA\Mcp\Modules\Mail\Presentation\MailMessages;
use OCA\Mcp\Modules\Mail\Presentation\MailRows;
use OCA\Mcp\Modules\Mail\Presentation\MailSendDraftMessages;
use OCA\Mcp\Modules\Mail\Presentation\MailSendMessages;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCP\App\IAppManager;

/** Resolves and signs the exact native draft, account and Sent folder shown before immediate send. */
final class SendDraftPlan {
	public const TOOL = 'mail_send_draft';

	/**
	 * @param GrantPolicy $grants Mail read permission for existing content.
	 * @param MailMessageLocator $locator Scoped message, folder and account.
	 * @param MailSendAccount $accounts Scoped sender and Sent folder.
	 * @param MailDraftSnapshot $source Native draft snapshot.
	 * @param PlanState $states HMAC confirmation.
	 * @param IAppManager $apps Mail version for Bcc behavior.
	 */
	public function __construct(
		private GrantPolicy $grants,
		private MailMessageLocator $locator,
		private MailSendAccount $accounts,
		private MailDraftSnapshot $source,
		private PlanState $states,
		private IAppManager $apps,
	) {}

	/**
	 * @param string $userId Authenticated actor.
	 * @param int $draftId Synced Mail message ID.
	 * @return array{account:object, message:MailSendRequest, html:bool, plainAlternative:?string, attachments:list<array{name:string,mime:string,bytes:string}>, parent:?string, plan:array<string,mixed>}
	 * @throws ToolFailure When the draft or its outbound address and content cannot be used.
	 */
	public function resolve(string $userId, int $draftId): array {
		if (!$this->grants->granted($userId, 'mail', 'read')) {
			throw new ToolFailure(MailSendDraftMessages::unavailable());
		}
		$found = $this->locator->locate($userId, $draftId);
		$account = $found['account'];
		$mailbox = $found['mailbox'];
		$mailboxId = (int)$mailbox->getId();
		if ($mailboxId !== (int)$account->getMailAccount()->getDraftsMailboxId()) {
			throw new ToolFailure(MailSendDraftMessages::unavailable());
		}
		$from = $this->accounts->resolve($userId, (int)$account->getId());
		$native = $this->source->read($userId, $found, $from['senderAddress']);
		$message = MailSendRequest::from($native['fields']);
		$html = $native['fields']['html'];
		$plainAlternative = $native['plainAlternative'];
		$attachments = $native['attachments'];
		$parent = $native['inReplyTo'] ?? null;
		$target = [
			'draftId' => $draftId,
			'accountId' => (int)$account->getId(),
			'draftsMailboxId' => $mailboxId,
			'sentMailboxId' => (int)$from['sent']->getId(),
			'from' => MailRows::text($from['senderAddress']),
		];
		$bcc = MailSendBccCopy::of($message, $this->apps);
		$state = $this->states->of(self::TOOL, $userId, [
			'draft' => $draftId,
			'uid' => (int)$found['message']->getUid(),
			'generation' => $native['generation'],
			'digest' => $native['digest'],
			...($parent === null ? [] : ['inReplyTo' => $parent]),
			'account' => $target['accountId'],
			'drafts' => $mailboxId,
			'draftsPath' => (string)$mailbox->getName(),
			'sent' => $target['sentMailboxId'],
			'sentPath' => (string)$from['sent']->getName(),
			'sender' => [$from['senderName'], $from['senderAddress']],
			'bccCopy' => $bcc,
		]);
		$plan = [
			'action' => self::TOOL,
			'target' => $target,
			'mail' => $message->recipients + ['subject' => VisibleText::markControls($message->subject),
				'body' => VisibleText::markControls($message->body, multiline: true), 'html' => $html]
				+ ($plainAlternative === null ? [] : ['plainAlternative' => VisibleText::markControls($plainAlternative, multiline: true)]),
			...($parent === null ? [] : ['inReplyTo' => $parent]),
			'attachments' => array_map(static fn (array $file): array => [
				'name' => VisibleText::markControls($file['name']), 'mime' => $file['mime'], 'size' => strlen($file['bytes']),
			], $attachments),
			'message' => CommonMessages::planNothingChanged(),
			'untrustedMailData' => true,
			'notice' => MailMessages::UNTRUSTED_NOTICE,
			'notes' => array_values(array_filter([
				MailSendMessages::mayLeave(), MailSendDraftMessages::movesToOutbox(),
				MailSendMessages::acceptedNotDelivered(), MailSendBccCopy::note($bcc),
				$parent === null ? null : \OCA\Mcp\Modules\Mail\Presentation\MailReplyMessages::answeredCopies(),
			])),
			PlanState::ARGUMENT => $state,
		];
		return compact('account', 'message', 'html', 'plainAlternative', 'attachments', 'parent', 'plan');
	}
}
