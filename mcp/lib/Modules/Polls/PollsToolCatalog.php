<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Polls;

use OCA\Mcp\Modules\Polls\Tools\UpdatePoll;
use OCA\Mcp\Modules\Polls\Tools\SetPollState;
use OCA\Mcp\Modules\Polls\Tools\AddOption;
use OCA\Mcp\Modules\Polls\Tools\UpdateOption;
use OCA\Mcp\Modules\Polls\Tools\ReorderOptions;
use OCA\Mcp\Modules\Polls\Tools\RemoveOption;
use OCA\Mcp\Modules\Polls\Tools\RestoreOption;
use OCA\Mcp\Modules\Polls\Tools\AddShare;
use OCA\Mcp\Modules\Polls\Tools\UpdateShare;
use OCA\Mcp\Modules\Polls\Tools\InviteShare;
use OCA\Mcp\Modules\Polls\Tools\CreatePoll;
use OCA\Mcp\Modules\Polls\Tools\ListLinks;
use OCA\Mcp\Modules\Polls\Tools\ListPolls;
use OCA\Mcp\Modules\Polls\Tools\ListVotes;
use OCA\Mcp\Modules\Polls\Tools\ReadPoll;
use OCA\Mcp\Modules\Polls\Tools\ReadResults;

/** The Polls tools in tools/list order. A new tool goes at the end. */
final class PollsToolCatalog {
	/** @var list<class-string<\OCA\Mcp\Mcp\Tools\Tool>> tool classes, in tools/list order */
	public const TOOLS = [
		ListPolls::class,
		ReadPoll::class,
		ListVotes::class,
		ReadResults::class,
		ListLinks::class,
		CreatePoll::class,
		UpdatePoll::class,
		SetPollState::class,
		AddOption::class,
		UpdateOption::class,
		ReorderOptions::class,
		RemoveOption::class,
		RestoreOption::class,
		AddShare::class,
		UpdateShare::class,
		InviteShare::class,
	];

	/** @var array<string,list<array{kind:string,id:string,calendar?:string}>|false> Optional Activity target, or explicit omission. */
	public const ACTIVITY_TARGETS = [
		'polls_create_poll' => false,
		'polls_update_poll' => false,
		'polls_set_poll_state' => false,
		'polls_add_option' => false,
		'polls_update_option' => false,
		'polls_reorder_options' => false,
		'polls_remove_option' => false,
		'polls_restore_option' => false,
		'polls_add_share' => false,
		'polls_update_share' => false,
		'polls_invite_share' => false,
	];

	/** Constant holder only; never instantiated. */
	private function __construct() {
	}
}
