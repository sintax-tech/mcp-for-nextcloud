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

	/** Published on the single attachment only if its batch is visible. */
	public const PREFER_BATCH = 'For several files on the same page, prefer collectives_attach_files.';

	/** English description of the batch tool for the model. */
	public const BATCH_DESCRIPTION = 'Copy up to 30 existing Nextcloud files into the attachments of one Collectives page, with one plan and one '
		. 'confirmation. Prefer it to repeated collectives_attach_file calls for the same page. Requires Collectives page edit and Files read '
		. 'access. Nothing is overwritten. The receipt lists every item and returns the Markdown of the verified copies in order; '
		. 'to show them on the page, insert it with one collectives_edit.';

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

	/** @param int $index zero-based position of the earlier item @return string two items ask for the same attachment name */
	public static function nameRepeated(int $index): string {
		return Translator::t('Item %d of the list uses the same attachment name. Choose another name.', [$index + 1]);
	}

	/** @param int $limit byte budget of one call @return string the files of a batch add up to more than that */
	public static function batchTooLarge(int $limit): string {
		return Translator::t('The files add up to more than %d bytes. Attach them in smaller lists.', [$limit]);
	}

	/** @return string the server cannot hold the next file in memory */
	public static function noRoomInMemory(): string {
		return Translator::t('The server has no memory left for the next file.');
	}

	/** @return string somebody changed the page or its attachment folder while the batch ran */
	public static function pageChanged(): string {
		return Translator::t('The page or its attachment folder changed, or is no longer available.');
	}

	/** @return string the access policy cannot be read now */
	public static function policyUnavailable(): string {
		return Translator::t('The access policy could not be read.');
	}

	/** @return string the batch stopped after a write it could not confirm */
	public static function stoppedUncertain(): string {
		return Translator::t('An attachment could not be confirmed.');
	}

	/** @return string the server failed in a way that has no client-safe detail */
	public static function unexpected(): string {
		return Translator::t('Unexpected error while accessing Nextcloud.');
	}

	/** @return string the attachment folder may exist */
	public static function folderUnconfirmed(): string {
		return Translator::t('The attachment folder could not be confirmed. Check the page attachments before trying again.');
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
