<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Talk;

use OCA\Mcp\Modules\Talk\Tools\ListConversations;
use OCA\Mcp\Modules\Talk\Tools\ListUnread;
use OCA\Mcp\Modules\Talk\Tools\ReadUnread;
use OCA\Mcp\Modules\Talk\Tools\ReadMessages;
use OCA\Mcp\Modules\Talk\Tools\Reply;
use OCA\Mcp\Modules\Talk\Tools\AttachFile;
use OCA\Mcp\Modules\Talk\Tools\QuoteFile;
use OCA\Mcp\Modules\Talk\Tools\MessageUser;
use OCA\Mcp\Modules\Talk\Tools\SendBatch;
use OCA\Mcp\Modules\Talk\Tools\CreateGroup;
use OCA\Mcp\Modules\Talk\Tools\ResolveFileConversation;
use OCA\Mcp\Modules\Talk\Tools\InitializeFileConversation;
use OCA\Mcp\Modules\Talk\Tools\JoinFileConversation;

/** Talk tools in their published order. Each newer tool comes last so the earlier ones stay in place. */
final class TalkToolCatalog {
	/** @var list<class-string<\OCA\Mcp\Mcp\Tools\Tool>> static discovery order */
	public const TOOLS = [
		ListConversations::class,
		ReadMessages::class,
		Reply::class,
		AttachFile::class,
		QuoteFile::class,
		MessageUser::class,
		SendBatch::class,
		CreateGroup::class,
		ListUnread::class,
		ReadUnread::class,
		ResolveFileConversation::class,
		InitializeFileConversation::class,
		JoinFileConversation::class,
	];

	/** @var array<string,list<array{kind:string,id:string,calendar?:string}>|false> Optional Activity target, or explicit omission. */
	public const ACTIVITY_TARGETS = [
		'talk_reply' => false,
		'talk_attach_file' => false,
		'talk_quote_file' => false,
		'talk_message_user' => false,
		'talk_send_batch' => false,
		'talk_create_group' => false,
		'talk_initialize_file_conversation' => false,
		'talk_join_file_conversation' => false,
	];

	/** Static catalog only. */
	private function __construct() {
	}
}
