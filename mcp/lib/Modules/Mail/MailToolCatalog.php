<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Mail;

use OCA\Mcp\Modules\Mail\Tools\ListAccounts;
use OCA\Mcp\Modules\Mail\Tools\ListMailboxes;
use OCA\Mcp\Modules\Mail\Tools\ListMessages;
use OCA\Mcp\Modules\Mail\Tools\SearchMessages;
use OCA\Mcp\Modules\Mail\Tools\ReadMessage;
use OCA\Mcp\Modules\Mail\Tools\ReadThread;
use OCA\Mcp\Modules\Mail\Tools\ReadAttachment;
use OCA\Mcp\Modules\Mail\Tools\SetFlags;
use OCA\Mcp\Modules\Mail\Tools\MoveMessage;
use OCA\Mcp\Modules\Mail\Tools\CreateDraft;
use OCA\Mcp\Modules\Mail\Tools\SendMessage;
use OCA\Mcp\Modules\Mail\Tools\SaveAttachment;
use OCA\Mcp\Modules\Mail\Tools\ReplyMessage;
use OCA\Mcp\Modules\Mail\Tools\ListTags;
use OCA\Mcp\Modules\Mail\Tools\SetTags;
use OCA\Mcp\Modules\Mail\Tools\SendDraft;
use OCA\Mcp\Modules\Mail\Tools\SetFlagsBatch;
use OCA\Mcp\Modules\Mail\Tools\Sync;

/** The Mail tools in their published order, including the conditional attachment read and the conditional reply. */
final class MailToolCatalog {
	/** @var list<class-string<\OCA\Mcp\Mcp\Tools\Tool>> published tool classes in tools/list order */
	public const TOOLS = [
		ListAccounts::class,
		ListMailboxes::class,
		ListMessages::class,
		SearchMessages::class,
		ReadMessage::class,
		ReadThread::class,
		ReadAttachment::class,
		SetFlags::class,
		MoveMessage::class,
		CreateDraft::class,
		SendMessage::class,
		SaveAttachment::class,
		ReplyMessage::class,
		ListTags::class,
		SetTags::class,
		SendDraft::class,
		SetFlagsBatch::class,
		Sync::class,
	];

	/** @var array<string,list<array{kind:string,id:string,calendar?:string}>|false> Optional Activity target, or explicit omission. */
	public const ACTIVITY_TARGETS = [
		'mail_set_flags' => false,
		'mail_move_message' => false,
		'mail_create_draft' => false,
		'mail_send_message' => false,
		'mail_save_attachment' => false,
		'mail_reply_message' => false,
		'mail_set_tags' => false,
		'mail_send_draft' => false,
		'mail_set_flags_batch' => false,
	];

	/** Static ordered catalog only. */
	private function __construct() {}
}
