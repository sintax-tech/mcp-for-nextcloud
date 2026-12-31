<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Mail;

use OCA\Mcp\Access\ResourceScope\{MailScopeResources, NativeMailAccounts, NativeResourceEnumerator};
use OCA\Mcp\Modules\Mail as Mail;
use OCA\Mcp\Modules\Notifications\Integration\{NotificationsGateway, NotificationsDismissal};
use OCA\Mcp\Modules\Routines\MailTasks\MailCardPlans;
use OCA\Mcp\Modules\Routines\Preparation\MailCandidates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/** Structural inventory complements behavioral tests: additions to the published catalog need an explicit scope path. */
final class MailScopeInventoryTest extends TestCase {
	/** @var list<array{class-string,string,class-string}> point, public method, work responsible for its scoped context */
	private const POINTS = [
		[Mail\Reading\MailSynchronize::class, 'run', Mail\Reading\MailSynchronize::class],
		[Mail\Reading\ListAccountsHandler::class, 'handle', Mail\Reading\ListAccountsHandler::class],
		[Mail\Reading\ListMailboxesHandler::class, 'handle', Mail\Reading\ListMailboxesHandler::class],
		[Mail\Reading\ListMessagesHandler::class, 'handle', Mail\Reading\ListMessagesHandler::class],
		[Mail\Reading\SearchMessagesHandler::class, 'handle', Mail\Reading\SearchMessagesHandler::class],
		[Mail\Reading\ReadMessageHandler::class, 'handle', Mail\Reading\ReadMessageHandler::class],
		[Mail\Reading\ReadThreadHandler::class, 'handle', Mail\Reading\ReadThreadHandler::class],
		[Mail\Reading\ReadAttachmentHandler::class, 'handle', Mail\Reading\ReadAttachmentHandler::class],
		[Mail\Editing\SetFlagsPreview::class, 'plan', Mail\Editing\SetFlagsPreview::class],
		[Mail\Editing\SetFlagsHandler::class, 'handle', Mail\Editing\SetFlagsHandler::class],
		[Mail\Moving\MoveMessageHandler::class, 'handle', Mail\Moving\MoveMessageHandler::class],
		[Mail\Creation\CreateDraftHandler::class, 'handle', Mail\Creation\CreateDraftHandler::class],
		[Mail\Sending\SendMessageHandler::class, 'handle', Mail\Sending\SendMessageHandler::class],
		[Mail\Writing\MailSaveContext::class, 'prepare', Mail\Writing\MailSaveContext::class],
		[Mail\Replying\MailReplySource::class, 'read', Mail\Replying\MailReplySource::class],
		[Mail\Reading\MailMessageReading::class, 'listMessages', Mail\Reading\MailMessageReading::class],
		[Mail\Reading\MailMessageTools::class, 'call', Mail\Reading\MailMessageTools::class],
		[Mail\Reading\MailAttachmentTools::class, 'call', Mail\Reading\MailAttachmentTools::class],
		[Mail\Editing\FlagMessageContext::class, 'forUser', Mail\Editing\FlagMessageContext::class],
		[Mail\Moving\MoveMessageContext::class, 'forUser', Mail\Moving\MoveMessageContext::class],
		[Mail\Creation\MailDraftTools::class, 'preview', Mail\Creation\MailDraftTools::class],
		[Mail\Sending\MailSendTools::class, 'preview', Mail\Sending\MailSendTools::class],
		[Mail\MailMeetingSearch::class, 'search', Mail\MailMeetingSearch::class],
		[Mail\MailMeetingSearch::class, 'folders', Mail\MailMeetingSearch::class],
		[Mail\MailCardSourceSteps::class, 'read', Mail\MailCardSourceSteps::class],
		[Mail\MailAttachmentSaveSteps::class, 'save', Mail\MailAttachmentSaveSteps::class],
		[MailCandidates::class, 'collect', Mail\MailMeetingSearch::class],
		[MailCardPlans::class, 'read', Mail\MailCardSourceSteps::class],
		[Mail\Integration\MailGateway::class, 'accounts', Mail\Integration\MailGateway::class],
		[Mail\Integration\MailGateway::class, 'ownedAccount', Mail\Integration\MailGateway::class],
		[Mail\Integration\MailGateway::class, 'mailboxes', Mail\Integration\MailGateway::class],
		[Mail\Integration\MailGateway::class, 'accountRow', Mail\Integration\MailGateway::class],
		[Mail\Integration\MailMessageGateway::class, 'mailboxes', Mail\Integration\MailMessageGateway::class],
		[Mail\Integration\MailMessageGateway::class, 'messageIds', Mail\Integration\MailMessageGateway::class],
		[Mail\Integration\MailMessageGateway::class, 'messages', Mail\Integration\MailMessageGateway::class],
		[Mail\Integration\MailMessageGateway::class, 'bodyMatches', Mail\Integration\MailMessageGateway::class],
		[Mail\Integration\MailMessageGateway::class, 'message', Mail\Integration\MailMessageGateway::class],
		[Mail\Integration\MailMessageGateway::class, 'mailbox', Mail\Integration\MailMessageGateway::class],
		[Mail\Integration\MailMessageGateway::class, 'thread', Mail\Integration\MailMessageGateway::class],
		[Mail\Integration\MailBodyReader::class, 'read', Mail\Reading\ReadMessageHandler::class],
		[Mail\Integration\MailBodyReader::class, 'envelope', Mail\Replying\MailReplySource::class],
		[Mail\Integration\MailAttachmentReader::class, 'read', Mail\Reading\ReadAttachmentHandler::class],
		[Mail\Integration\MailSaveReader::class, 'read', Mail\Writing\MailSaveContext::class],
		[Mail\Integration\MailFlagStore::class, 'read', Mail\Editing\SetFlagsPreview::class],
		[Mail\Integration\MailFlagStore::class, 'open', Mail\Editing\SetFlagsHandler::class],
		[Mail\Integration\MailMoveStore::class, 'move', Mail\Moving\MoveMessageHandler::class],
		[Mail\Integration\MailDraftStore::class, 'create', Mail\Creation\CreateDraftHandler::class],
		[Mail\Integration\MailDraftAppend::class, 'append', Mail\Creation\CreateDraftHandler::class],
		[Mail\Integration\MailSendOutbox::class, 'send', Mail\Sending\SendMessageHandler::class],
		[Mail\MailLinks::class, 'message', Mail\Reading\ReadMessageHandler::class],
		[Mail\Reading\ReadThreadHandler::class, 'handle', Mail\Reading\ReadThreadHandler::class],
		[NativeResourceEnumerator::class, 'candidates', MailScopeResources::class],
		[Mail\Creation\MailDraftTools::class, 'call', Mail\Creation\MailDraftTools::class],
		[Mail\Sending\MailSendTools::class, 'call', Mail\Sending\MailSendTools::class],
		// MA-56: the target account/Drafts context is authorized before every attachment inspection/copy/save/read-back.
		[Mail\Attaching\MailDraftFiles::class, 'preview', Mail\Creation\CreateDraftPreview::class],
		[Mail\Attaching\MailDraftFiles::class, 'prepare', Mail\Creation\CreateDraftHandler::class],
		[Mail\Attaching\MailDraftFiles::class, 'cleanup', Mail\Creation\CreateDraftHandler::class],
		[Mail\Integration\MailAttachedDraftStore::class, 'create', Mail\Creation\CreateDraftHandler::class],
		[Mail\Integration\MailDraftAttachmentReceipt::class, 'before', Mail\Creation\CreateDraftHandler::class],
		[Mail\Integration\MailDraftAttachmentReceipt::class, 'verify', Mail\Creation\CreateDraftHandler::class],
		[Mail\Integration\MailLocalAttachmentCopies::class, 'create', Mail\Creation\CreateDraftHandler::class],
		[Mail\Integration\MailLocalAttachmentCopies::class, 'verify', Mail\Creation\CreateDraftHandler::class],
		[Mail\Integration\MailLocalAttachmentCopies::class, 'remove', Mail\Creation\CreateDraftHandler::class],
		// SC-MA review: notifications are Mail consumers even though they live in the Notifications module.
		[NotificationsGateway::class, 'latest', Mail\Integration\MailObjectAccounts::class],
		[NotificationsDismissal::class, 'apply', Mail\Integration\MailObjectAccounts::class],
		// MT-52: admit the selected account/message before tag reads and native effects.
		[Mail\Reading\ListTagsHandler::class, 'handle', Mail\Reading\ListTagsHandler::class],
		[Mail\Tagging\SetTagsPreview::class, 'plan', Mail\Tagging\SetTagsPreview::class],
		[Mail\Tagging\SetTagsHandler::class, 'handle', Mail\Tagging\SetTagsHandler::class],
		[Mail\Integration\MailTagGateway::class, 'apply', Mail\Tagging\SetTagsHandler::class],
		[Mail\Integration\MailTagKeywordWriter::class, 'apply', Mail\Tagging\SetTagsHandler::class],
		[Mail\Sending\SendDraftPreview::class, 'plan', Mail\Sending\SendDraftPlan::class],
		[Mail\Sending\SendDraftHandler::class, 'handle', Mail\Sending\SendDraftPlan::class],
		[Mail\Integration\MailDraftSource::class, 'read', Mail\Sending\SendDraftPlan::class],
		[Mail\Integration\MailDraftDelivery::class, 'deliver', Mail\Sending\SendDraftPlan::class],
		// LT-5: every message of a list passes the same locator and gateway as the single tool, in the plan and before its change.
		[Mail\Editing\SetFlagsBatchPreview::class, 'plan', Mail\Editing\SetFlagsBatchPreview::class],
		[Mail\Editing\SetFlagsBatchHandler::class, 'handle', Mail\Editing\SetFlagsBatchHandler::class],
		[Mail\Integration\MailFlagStore::class, 'read', Mail\Editing\SetFlagsBatchPreview::class],
		[Mail\Integration\MailFlagStore::class, 'open', Mail\Editing\SetFlagsBatchHandler::class],
	];

	/** @return iterable<string,array{class-string,string,class-string}> the Mail tool scope entrypoints */
	public static function points(): iterable {
		foreach (self::POINTS as $i => [$class, $method, $guard]) { yield $i . ':' . $class . '::' . $method => [$class, $method, $guard]; }
	}

	/** @return void each recorded point remains public and its responsible work still receives an injectable boundary */
	#[DataProvider('points')]
	public function testInventoryRetainsItsScopeBoundary(string $class, string $method, string $guard): void {
		self::assertTrue((new ReflectionMethod($class, $method))->isPublic());
		self::assertTrue($this->reachesBoundary($guard, []), $guard . ' no longer receives a Mail resource boundary');
	}

	/** @return void a new published tool cannot bypass the inventory without a deliberate scope decision */
	public function testEveryPublishedToolHasAnExplicitInventoriedScopePath(): void {
		$expected = ['mail_list_accounts', 'mail_list_mailboxes', 'mail_list_messages', 'mail_search_messages', 'mail_read_message',
			'mail_read_thread', 'mail_read_attachment', 'mail_set_flags', 'mail_move_message', 'mail_create_draft', 'mail_send_message',
			'mail_save_attachment', 'mail_reply_message', 'mail_list_tags', 'mail_set_tags', 'mail_send_draft', 'mail_set_flags_batch', 'mail_sync'];
		$actual = [];
		foreach (Mail\MailModule::catalog() as $class) {
			$actual[] = $class::definition()->name;
			self::assertTrue($this->reachesBoundary($class, []), $class . ' bypasses all injectable Mail boundaries');
		}
		self::assertSame($expected, $actual);
		self::assertCount(78, self::POINTS);
	}

	/**
	 * Reflection follows Mail constructor dependencies, stopping at the boundaries replaced in MailRegistration.
	 * This structural check does not replace native tests of order, non-disclosure, revocation or container bindings.
	 *
	 * @param class-string $class work whose constructor graph is inspected
	 * @param list<class-string> $seen visited types, to stop cycles
	 * @return bool whether the work can receive a decorated boundary (or the native administrative account port)
	 */
	private function reachesBoundary(string $class, array $seen): bool {
		if (in_array($class, [Mail\Integration\MailGateway::class, Mail\Integration\MailMessageGateway::class, NativeMailAccounts::class], true)) { return true; }
		if (in_array($class, $seen, true)) { return false; }
		if ($class === Mail\Reading\MailSearchListing::class) { $class = Mail\Reading\MailMessageReading::class; }
		if (!str_starts_with($class, 'OCA\\Mcp\\Modules\\Mail\\') && $class !== MailScopeResources::class) { return false; }
		$seen[] = $class;
		foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
			$type = $parameter->getType();
			if ($type instanceof ReflectionNamedType && !$type->isBuiltin() && $this->reachesBoundary($type->getName(), $seen)) { return true; }
		}
		return false;
	}
}
