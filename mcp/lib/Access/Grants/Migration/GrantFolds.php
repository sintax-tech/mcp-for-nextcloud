<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Grants\Migration;

/**
 * Every fold of stored grants this version applies, in order. A fold runs once per installation (GrantFoldRunner
 * records its id) and is never edited once released: a later change of the catalog adds a new fold with a new id.
 */
final class GrantFolds {
	/** Prevents instantiation of the immutable list. */
	private function __construct() {
	}

	/** @return list<GrantFold> the folds, validated against the current catalog when built */
	public static function all(): array {
		return [
			CalendarGrantFold::fold(),
			new GrantFold('1.6.0-mail', 'mail', [
				new FoldRule('read', ['read', 'messages'], FoldRule::ALL),
				new FoldRule('read_attachments', ['attachments'], FoldRule::BASE, 'attachments'),
				new FoldRule('save_attachments', ['save'], FoldRule::BASE, 'save'),
				new FoldRule('draft', ['draft', 'attach_files'], FoldRule::ALL),
				new FoldRule('send', ['send', 'reply'], FoldRule::ALL),
			], [
				'read' => true,
				'messages' => false,
				'attachments' => false,
				'save' => false,
				'draft' => false,
				'attach_files' => false,
				'send' => false,
				'reply' => false,
			]),
			FilesGrantFold::fold(),
			DeckCommentsGrantFold::fold(),
			FormsSettingsGrantFold::fold(),
			DeckShareGrantFold::fold(),
			FormsShareGrantFold::fold(),
			DeckBoardsGrantFold::fold(),
			FormsLinkGrantFold::fold(),
			TablesDeleteGrantFold::fold(),
			FormsDeleteGrantFold::fold(),
			TablesAppsGrantFold::fold(),
			TablesImportGrantFold::fold(),
		];
	}

	/** @param list<GrantFold> $pending All folds pending at the start of the upgrade.
	 * @return list<GrantFold> Folds that recognize the preset of the installed release. */
	public static function forPendingUpgrade(array $pending): array {
		$ids = array_column($pending, 'id');
		return array_map(static fn (GrantFold $fold): GrantFold => match ($fold->id) {
			DeckShareGrantFold::ID => DeckShareGrantFold::fold(in_array(DeckCommentsGrantFold::ID, $ids, true)),
			FormsShareGrantFold::ID => FormsShareGrantFold::fold(in_array(FormsSettingsGrantFold::ID, $ids, true)),
			DeckBoardsGrantFold::ID => DeckBoardsGrantFold::fold(in_array(DeckShareGrantFold::ID, $ids, true), in_array(DeckCommentsGrantFold::ID, $ids, true)),
			FormsLinkGrantFold::ID => FormsLinkGrantFold::fold(
				in_array(FormsSettingsGrantFold::ID, $ids, true), in_array(FormsShareGrantFold::ID, $ids, true)),
			FormsDeleteGrantFold::ID => FormsDeleteGrantFold::fold(in_array(FormsSettingsGrantFold::ID, $ids, true),
				in_array(FormsShareGrantFold::ID, $ids, true), in_array(FormsLinkGrantFold::ID, $ids, true)),
			TablesAppsGrantFold::ID => TablesAppsGrantFold::fold(in_array(TablesDeleteGrantFold::ID, $ids, true)),
			TablesImportGrantFold::ID => TablesImportGrantFold::fold(in_array(TablesDeleteGrantFold::ID, $ids, true), in_array(TablesAppsGrantFold::ID, $ids, true)),
			default => $fold,
		}, $pending);
	}
}
