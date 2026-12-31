<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Platform\Text\VisibleText;

/** Public wording and display projection for direct Tables access. */
final class NodeShareText {
	/** Native permission names and their display order. */
	public const PERMISSIONS = ['read', 'create', 'update', 'delete', 'manage'];
	/** @return string Published scope of the direct listing. */
	public static function directNotice(): string {
		return Translator::t('This list shows direct shares and applications you can see. It does not calculate effective access.');
	}
	/** @return string An explanation of the manage bit. */
	public static function manageNotice(): string {
		return Translator::t('Manage allows reading, creating, editing and deleting rows, managing the structure and sharing with others. Edit and delete also allow reading.');
	}
	/** @return string Approval prompt for an increase on the owner's own table. */
	public static function increaseNotice(): string {
		return Translator::t('This change increases the recipient\'s permissions. Repeat with confirm_shared: true only after agreement.');
	}
	/** @return string Conditional notice about reducing the actor's own manage permission. */
	public static function selfReduction(): string {
		return Translator::t('You may lose management access.');
	}
	/** @return string Consequence of taking manage rights away from a recipient. */
	public static function applicationsKeepAccess(): string {
		return Translator::t('Applications already created by this recipient can still use the data.');
	}
	/** @return string Scope of the effective permission projection. */
	public static function effectiveNotice(): string {
		return Translator::t('Effective permissions are for this share only. The recipient may also have access through a group or an application.');
	}

	/** @return string Receipt when a share permission change cannot be verified. */
	public static function uncertain(): string {
		return Translator::t('The resulting share permissions could not be verified. Check the share before trying again.');
	}
	/** @return string Native restriction when sharing is disabled. */
	public static function sharingDisabled(): string {
		return Translator::t('Sharing is disabled for your account. You can only remove manage permission from an existing share.');
	}
	/** @param array<string,bool> $bits Stored flags for one share. @return array<string,bool> Access implied by that share alone. */
	public static function effective(array $bits): array {
		if ($bits['manage']) return array_fill_keys(self::PERMISSIONS, true);
		$bits['read'] = $bits['read'] || $bits['update'] || $bits['delete'];
		return $bits;
	}
	/** @param array<string,mixed> $value Display data. @return array<string,mixed> Marked third-party labels with exact technical IDs. */
	public static function display(array $value): array {
		return VisibleText::fields($value, ['title', 'name', 'recipientName']);
	}
}
