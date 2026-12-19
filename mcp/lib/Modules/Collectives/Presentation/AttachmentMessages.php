<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Collectives\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Platform\Text\VisibleText;

/** User-visible refusals, description and Markdown for a page attachment. */
final class AttachmentMessages {
	/** English tool description for the model. */
	public const DESCRIPTION = 'Copy one existing Nextcloud file into a Collectives page’s attachments. '
		. 'Requires Collectives page edit and Files read access. Nothing is overwritten. '
		. 'After confirmation, use the returned Markdown with collectives_edit.';

	/** @return string the native basename rules rejected the requested name */
	public static function invalidName(): string {
		return Translator::t('Enter a valid attachment filename.');
	}

	/** @return string a known visible attachment already has the requested name */
	public static function nameTaken(): string {
		return Translator::t('A page attachment already has this name. Choose another attachment name.');
	}

	/** @return string Nextcloud does not allow writing the resolved destination */
	public static function destinationReadOnly(): string {
		return Translator::t('Nextcloud does not allow creating an attachment in this page’s folder.');
	}

	/** @return string native locking is necessary to prevent replacement of another writer's file */
	public static function lockingRequired(): string {
		return Translator::t('Nextcloud file locking is required to create an attachment without overwriting another file.');
	}

	/** @param int $limit effective byte budget @return string the file would exceed that budget */
	public static function tooLarge(int $limit): string {
		return Translator::t('The attachment exceeds the limit of %d bytes.', [$limit]);
	}

	/** @return string recovery guidance when writing or verification could not finish */
	public static function uncertain(): string {
		return Translator::t('The attachment may be incomplete. Check the page attachments before trying again.');
	}

	/** @return string explanation of the copy in the preview */
	public static function copyNotice(): string {
		return Translator::t('The source file stays in place. Anyone who can read the page may see the attachment.');
	}

	/**
	 * @param string $directory native attachment folder basename
	 * @param string $name actual attachment basename
	 * @return string Markdown that points to the native page attachment
	 */
	public static function markdown(string $directory, string $name): string {
		$label = VisibleText::markControls($name);
		$label = str_replace(['\\', '[', ']', '<', '>', '&', '`', '*', '_'], ['\\\\', '\\[', '\\]', '\\<', '\\>', '\\&', '\\`', '\\*', '\\_'], $label);
		return '![' . $label . '](' . $directory . '/' . rawurlencode($name) . ')';
	}
}
