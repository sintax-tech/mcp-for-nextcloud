<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Presentation;

use OCA\Mcp\L10n\Translator;

/** User-facing wording for native Tables applications. */
final class ApplicationMessages {
	public const LIST = 'List Tables applications visible to your account.';
	public const READ = 'Read a Tables application and the tables and views you can access through it.';
	public const CREATE = 'Create a Tables application with optional tables and views. Preview first, then confirm.';
	public const UPDATE = 'Update a Tables application name, icon or description while keeping its items and order.';
	public const ITEMS = 'Add, remove or change the permissions of specific tables and views in a Tables application while keeping its other items.';

	/** @return string Native access or the MCP resource scope refused the operation. */
	public static function refused(): string { return Translator::t('The application or one of its items is unavailable for this operation.'); }
	/** @return string The requested icon is not in the installed Tables icon set. */
	public static function icon(): string { return Translator::t('Choose a Material Design icon name available in Tables, such as apps.'); }
	/** @return string Only one action is allowed per table or view. */
	public static function duplicate(): string { return Translator::t('Specify each table or view only once.'); }
	/** @return string The caller needs to choose the correct item action. */
	public static function itemAction(): string { return Translator::t('Use add for new items, and remove or set_permissions for items already in the application.'); }
	/** @return string At least one setting or item must change. */
	public static function noChange(): string { return Translator::t('There are no application changes to apply.'); }
	/** @return string Native persistence could not be verified. */
	public static function uncertain(): string { return Translator::t('Tables could not verify the complete application change. Check the application in Tables before trying again.'); }
	/** @return string Some observed values differ from the reviewed result. */
	public static function partial(): string { return Translator::t('Tables saved an application that differs from the plan. Review the observed items and settings.'); }
	/** @return string The audience has a separate authorization frontier. */
	public static function shared(): string { return Translator::t('Review the application audience and confirm the shared impact separately.'); }
	/** @return string Exact state or audience is now different. */
	public static function changed(): string { return Translator::t('The application or its audience changed. Review this new plan.'); }
	/** @return string Explain the scope of revocation. */
	public static function removal(): string { return Translator::t('Removed items lose access through this application. The underlying tables and views and access granted elsewhere stay in place.'); }
	/** @return string A large application cannot be completely reviewed. */
	public static function budget(): string { return Translator::t('This application has too many items or recipients to review through MCP. Review it in Tables.'); }
	/** @return string Native context ownership grants all permissions through the application. */
	public static function ownerAccess(): string { return Translator::t('The application owner has full access to items included in the application.'); }
	/** @return string A direct share takes precedence. */
	public static function directAccess(): string { return Translator::t('People with a direct share keep the permissions of that share.'); }
	/** @return string Meaning of granting manage. */
	public static function managePermission(): string { return Translator::t('Manage permits changing the structure and sharing the item with others.'); }
	/** @return string Explain why CRLF input was refused. */
	public static function descriptionLineEndings(): string { return Translator::t('Use LF line breaks in the application description. Carriage returns are not supported.'); }
}
