<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\L10n\Translator;

/** Tool descriptions, parameter descriptions and user messages for Files tagging. */
final class TaggingMessages {
	/** Static texts only. */
	private function __construct() {
	}

	/** @return string description of files_list_tags */
	public static function listTagsTool(): string {
		return 'List the collaborative (system) tags of one file or folder the user can see, read through the native '
			. 'Nextcloud tag relation. Only tags the user may see are returned, each with its id, name and the native '
			. 'flags user_visible, user_assignable and can_assign. Tags the administrator uses to hide files from MCP are '
			. 'never listed. A hidden, missing or unreadable path is answered as not found. Read-only.';
	}

	/** @return string description of files_set_tag */
	public static function setTagTool(): string {
		return 'Assign one existing collaborative (system) tag to one file or folder, or remove it, through the native '
			. 'Nextcloud tag relation. Name the tag by tag_id (from files_list_tags) or by its exact name, never both. '
			. 'Only user-visible tags can be named: invisible tags are refused, also for administrators. Nextcloud then '
			. 'decides as in the web interface: the user must be allowed to assign the tag and to change the file. Tags the administrator uses to hide files from MCP can never be '
			. 'assigned or removed here. A hidden, missing or unchangeable file and an unknown or unusable tag get the '
			. 'same not-found answer. Tags are seen by everyone who sees the file and may start automated rules. No '
			. 'file content changes and nothing is deleted. Requires the files.tags permission, a plan, confirm: true '
			. 'with its plan_state, and confirm_shared for a file of someone else.';
	}

	/** @return string description of files_list_visible_tags */
	public static function listVisibleTagsTool(): string {
		return 'List the collaborative (system) tags of this Nextcloud that users can see, one page at a time, in the '
			. 'native order by name, read from the native tag catalog. Each tag comes with its id, name and the native flags '
			. 'user_visible, user_assignable and can_assign (whether this user may assign it). Invisible tags are never '
			. 'listed, also for administrators, and neither are the tags the administrator uses to hide files from MCP. '
			. 'next_offset gives the offset of the next page and is null on the last one. Nothing about a tag changes: '
			. 'use files_set_tag to assign one to a file. Read-only.';
	}

	/** @return string description of the limit parameter of files_list_visible_tags */
	public static function visibleTagsLimit(): string {
		return 'Maximum number of tags in this page.';
	}

	/** @return string description of the offset parameter of files_list_visible_tags */
	public static function visibleTagsOffset(): string {
		return 'Tags to skip; use the next_offset of the previous page.';
	}

	/** @return string description of files_search_by_tag */
	public static function searchByTagTool(): string {
		return 'Find the files and folders that carry one collaborative (system) tag, by its exact name, inside the user\'s '
			. 'files or one folder of them, one page at a time. Only a tag users can see is accepted, also for '
			. 'administrators; an unknown, invisible or ambiguous name gets the same tag-not-found answer. Each result is '
			. 'confirmed to carry that very tag and to be reachable by the user before it is listed, with the same entry '
			. 'as files_search. A page can hold fewer results than the limit, or none, while next_cursor is set: continue '
			. 'with next_cursor until it is null. Files hidden from MCP never appear and are never counted. Read-only.';
	}

	/** @return string description of the tag parameter of files_search_by_tag */
	public static function searchTagName(): string {
		return 'Exact name of a tag users can see, as files_list_visible_tags returns it.';
	}

	/** @return string description of the folder parameter of files_search_by_tag */
	public static function searchFolder(): string {
		return 'Folder to search in, with its subfolders; the whole of the user\'s files when omitted.';
	}

	/** @return string description of the limit parameter of files_search_by_tag */
	public static function searchLimit(): string {
		return 'Maximum number of native results this page looks at.';
	}

	/** @return string description of the cursor parameter of files_search_by_tag */
	public static function searchCursor(): string {
		return 'The next_cursor of the previous page of the same search; omit it for the first page.';
	}

	/** @return string refusal of a malformed files_search_by_tag cursor */
	public static function invalidCursor(): string {
		return Translator::t('The cursor is not valid; start again without it.');
	}

	/** @return string refusal of a cursor issued for another tag, folder or user */
	public static function foreignCursor(): string {
		return Translator::t('The cursor belongs to another folder or other filters; repeat the same search or start again without it.');
	}

	/** @return string description of the tag_id parameter */
	public static function tagId(): string {
		return 'ID of an existing tag, as files_list_tags or files_list_visible_tags returns it. Give tag_id or tag, not both.';
	}

	/** @return string description of the tag parameter */
	public static function tagName(): string {
		return 'Exact name of an existing tag, as Nextcloud shows it. Give tag_id or tag, not both.';
	}

	/** @return string description of the assigned parameter */
	public static function assigned(): string {
		return 'true to assign the tag to the file, false to remove it from the file.';
	}

	/** @return string refusal when both or neither of tag_id and tag are given */
	public static function oneOfTagIdOrName(): string {
		return Translator::t('Give exactly one of tag_id and tag.');
	}

	/** @return string refusal when the files.tags permission was withdrawn after the plan */
	public static function notAllowed(): string {
		return Translator::t('Changing file tags is not allowed for your account.');
	}

	/** @return string warning attached to a plan whose state changed since the approved one */
	public static function planChanged(): string {
		return Translator::t('The file or its tags changed since the plan. Review this new plan before confirming again.');
	}

	/** @return string error of a confirmed change the native pipeline did not finish */
	public static function writeFailed(): string {
		return Translator::t('Nextcloud did not finish the tag change. The tags read back now are shown.');
	}

	/** @return string error of a confirmed change the native pipeline did not finish and whose result could not be read back */
	public static function writeUncertain(): string {
		return Translator::t('Nextcloud did not finish the tag change and its tags could not be read back, so it is not known whether the change happened. Check the item before trying again.');
	}
}
