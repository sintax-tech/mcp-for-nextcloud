<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Replying;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Modules\Mail\Locating\MailCacheGeneration;
use OCA\Mcp\Modules\Mail\MailModule;
use OCA\Mcp\Modules\Mail\Presentation\MailMessages;
use OCA\Mcp\Modules\Mail\Presentation\MailReplyMessages;
use OCA\Mcp\Modules\Mail\Presentation\MailRows;
use OCA\Mcp\Modules\Mail\Presentation\MailSendMessages;
use OCA\Mcp\Modules\Mail\Sending\MailSendBccCopy;
use OCA\Mcp\Modules\Mail\Sending\MailSendRequest;
use OCP\App\IAppManager;

/**
 * The plan of a reply and its state. The plan shows the account it is sent from, the message answered, the exact
 * recipients, subject and text, and always says that the Mail app marks the message answered and may mark copies in
 * other folders of the account, without naming or counting them: the Mail app does not say which (D10). The state
 * covers everything the confirmed call depends on: the message answered, its folder, UID generation and Message-ID,
 * the account, its sender and Sent folder, the Reply-To read from the server and the reply itself.
 */
final class MailReplyPlan {
	/** MCP tool name of the plan. */
	public const TOOL = 'mail_reply_message';

	/**
	 * @param PlanState $states the instance's plan states
	 * @param GrantPolicy $grants whether the user may read the account's address and folder names
	 * @param IAppManager $apps the installed Mail version, for the Bcc note
	 */
	public function __construct(
		private PlanState $states,
		private GrantPolicy $grants,
		private IAppManager $apps,
	) {
	}

	/**
	 * @param string $userId authenticated user UID
	 * @param array{found: array{message: object, mailbox: object, account: object}, from: array{account: object, sent: object, senderName: string, senderAddress: string}, inReplyTo: string, original: array<string, mixed>} $source
	 *     the message answered and its account, from {@see MailReplySource::read()}
	 * @param MailSendRequest $reply the reply worked out from it
	 * @param bool $changed whether a confirmed call found this instead of the approved plan: a warning says so first
	 * @return array<string, mixed> the plan
	 */
	public function plan(string $userId, array $source, MailSendRequest $reply, bool $changed = false): array {
		$message = $source['found']['message'];
		$target = ['accountId' => (int)$source['from']['account']->getId(), 'sentMailboxId' => (int)$source['from']['sent']->getId()];
		$notes = [MailReplyMessages::answeredCopies(), MailReplyMessages::parentOnly(), MailReplyMessages::notQuoted(),
			MailSendMessages::mayLeave(), MailSendMessages::acceptedNotDelivered(), MailSendMessages::eachConfirmSends()];
		$bccNote = MailSendBccCopy::note(MailSendBccCopy::of($reply, $this->apps));
		if ($bccNote !== null) {
			$notes[] = $bccNote;
		}
		if ($this->grants->granted($userId, MailModule::MODULE, 'read')) {
			$target['from'] = MailRows::text($source['from']['senderAddress']);
			$target['fromName'] = MailRows::text($source['from']['senderName']);
			$target['sentPath'] = MailRows::text((string)$source['from']['sent']->getName());
		} else {
			$notes[] = MailSendMessages::fromOwnAddress();
		}
		return [
			'action' => self::TOOL,
			'target' => $target,
			'answers' => ['messageId' => (int)$message->getId(), 'mailboxId' => (int)$source['found']['mailbox']->getId(),
				'subject' => MailRows::text($source['original']['subject'])],
			'mail' => $reply->recipients + ['subject' => MailRows::text($reply->subject), 'body' => $reply->body],
			'message' => CommonMessages::planNothingChanged(),
			'notes' => $notes,
			'untrustedMailData' => true,
			'notice' => MailMessages::UNTRUSTED_NOTICE,
			PlanState::ARGUMENT => $this->state($userId, $source, $reply),
		] + ($changed ? ['warnings' => [['message' => MailReplyMessages::planChanged()]]] : []);
	}

	/**
	 * @param string $userId authenticated user UID
	 * @param array{found: array{message: object, mailbox: object, account: object}, from: array{account: object, sent: object, senderName: string, senderAddress: string}, inReplyTo: string, original: array<string, mixed>} $source
	 *     the message answered and its account
	 * @param MailSendRequest $reply the reply worked out from it
	 * @return string the state
	 */
	public function state(string $userId, array $source, MailSendRequest $reply): string {
		$message = $source['found']['message'];
		return $this->states->of(self::TOOL, $userId, [
			'message' => (int)$message->getId(),
			'mailbox' => (int)$source['found']['mailbox']->getId(),
			'uid' => (int)$message->getUid(),
			'generation' => MailCacheGeneration::of($source['found']['mailbox']),
			'inReplyTo' => $source['inReplyTo'],
			'original' => $source['original'],
			'account' => (int)$source['from']['account']->getId(),
			'senderName' => $source['from']['senderName'],
			'senderAddress' => $source['from']['senderAddress'],
			'sent' => (int)$source['from']['sent']->getId(),
			'sentPath' => (string)$source['from']['sent']->getName(),
			'recipients' => $reply->recipients,
			'subject' => $reply->subject,
			'body' => hash('sha256', $reply->body),
			'bccCopy' => MailSendBccCopy::of($reply, $this->apps),
		]);
	}
}
