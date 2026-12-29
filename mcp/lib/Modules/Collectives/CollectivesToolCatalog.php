<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Collectives;

use OCA\Mcp\Modules\Collectives\Tools\AddMember;
use OCA\Mcp\Modules\Collectives\Tools\AttachFile;
use OCA\Mcp\Modules\Collectives\Tools\AttachFiles;
use OCA\Mcp\Modules\Collectives\Tools\CreateCollective;
use OCA\Mcp\Modules\Collectives\Tools\CreatePage;
use OCA\Mcp\Modules\Collectives\Tools\EditPage;
use OCA\Mcp\Modules\Collectives\Tools\ListCollectives;
use OCA\Mcp\Modules\Collectives\Tools\ListMembers;
use OCA\Mcp\Modules\Collectives\Tools\ListPages;
use OCA\Mcp\Modules\Collectives\Tools\MovePage;
use OCA\Mcp\Modules\Collectives\Tools\ReadPage;
use OCA\Mcp\Modules\Collectives\Tools\RemoveMember;
use OCA\Mcp\Modules\Collectives\Tools\SearchPages;
use OCA\Mcp\Modules\Collectives\Tools\SetMemberLevel;

/** The Collectives tools in tools/list order. A new tool goes at the end. */
final class CollectivesToolCatalog {
	/** @var list<class-string<\OCA\Mcp\Mcp\Tools\Tool>> tool classes, in tools/list order */
	public const TOOLS = [
		ListCollectives::class,
		ListPages::class,
		ReadPage::class,
		SearchPages::class,
		CreatePage::class,
		EditPage::class,
		MovePage::class,
		CreateCollective::class,
		ListMembers::class,
		AddMember::class,
		SetMemberLevel::class,
		RemoveMember::class,
		AttachFile::class,
		AttachFiles::class,
	];

	/** @var array<string,list<array{kind:string,id:string,calendar?:string}>|false> Optional Activity target, or explicit omission. */
	public const ACTIVITY_TARGETS = [
		'collectives_create' => false,
		'collectives_edit' => false,
		'collectives_move' => false,
		'collectives_create_collective' => false,
		'collectives_add_member' => false,
		'collectives_set_member_level' => false,
		'collectives_remove_member' => false,
		'collectives_attach_file' => false,
		'collectives_attach_files' => false,
	];

	/** Constant holder only; never instantiated. */
	private function __construct() {
	}
}
