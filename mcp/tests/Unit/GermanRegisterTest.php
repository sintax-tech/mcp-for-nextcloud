<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Nextcloud's de locale addresses the reader as du. Third-person pronouns may still be capitalized. */
final class GermanRegisterTest extends TestCase {
	/** @var array<string,list<string>> Exact third-person phrases, limited to the corresponding source key. */
	private const THIRD_PERSON = [
		// The permission can be granted.
		'Full access in Deck now includes managing board access. The upgrade kept this permission off in the policies listed below. You can grant it in the permission settings.' => [
			'Sie lässt sich in den Berechtigungseinstellungen erteilen.',
		],
		// The reference is single-use.
		'A reference lets an administrator protect one occurrence of your event for everyone without seeing its title, date or owner. It can be used once and you can revoke it before it is used.' => [
			'Sie kann einmal verwendet werden',
		],
		// The restrictions have an unknown state.
		'Missing-group restrictions could not be read. Their state is unknown.' => [
			'Ihr Zustand ist unbekannt.',
		],
		// The restriction does not return.
		'Remove the {module} restriction of missing group {group}? It will not return if this GID is recreated. You can undo the saved change.' => [
			'Sie kehrt nicht zurück',
		],
		// The resource scopes have an unknown state.
		'Group resource scopes could not be read. Their state is unknown.' => [
			'Ihr Zustand ist unbekannt.',
		],
		// The notification cannot be restored.
		'Dismissing this notification is permanent. It cannot be restored, and devices are told to drop it.' => [
			'Sie kann nicht wiederhergestellt werden',
		],
		// The file is open or locked.
		'The file is locked: it is open in an editor or another person locked it. Close it, or ask whoever locked it to unlock it, and then try again.' => [
			'Sie ist in einem Editor geöffnet',
		],
		// The note could not be restored.
		'Deletion blocked: the trash bin (files_trashbin) is not active for this note, so it would not be recoverable.' => [
			'Sie wäre nicht wiederherstellbar.',
		],
		// The listed readers need the permission.
		'_Who may read the log: administrators and the members of %n group ({names}). Each of them also needs the “Server log” permission in the “Access and permissions” tab._::_Who may read the log: administrators and the members of %n groups ({names}). Each of them also needs the “Server log” permission in the “Access and permissions” tab._' => [
			'Sie benötigen außerdem die Berechtigung',
		],
		// The AI is asked to use a fallback.
		'Workflow OCR is not active. Scanned PDFs and images have no text for the AI; it is told to ask you or to view the page as an image.' => [
			'Sie wird aufgefordert',
		],
		// The uploaded file appears afterwards.
		'Nothing was changed. After your approval a single-use upload link is issued that creates this new file; the file only appears once the bytes are sent to it.' => [
			'Sie erscheint erst',
		],
		// The log tools require a file log.
		'This server writes its log to %s, not to a file, so the server log tools stay hidden. They need the file log, the default of Nextcloud.' => [
			'Sie benötigen das von Nextcloud standardmäßig verwendete Dateiprotokoll.',
		],
		// The connections belong to the affected users.
		'_%n user loses “Can connect” and the access it gives. Their MCP connections are revoked, and undoing this does not sign them back in._::_%n users lose “Can connect” and the access it gives. Their MCP connections are revoked, and undoing this does not sign them back in._' => [
			'Ihre MCP-Verbindungen werden widerrufen.',
		],
		// The hidden grant or grants are removed.
		'_%n of these values is in a permission the table does not show for that user. It is removed too._::_%n of these values are in permissions the table does not show for those users. They are removed too._' => [
			'Sie wird ebenfalls entfernt.', 'Sie werden ebenfalls entfernt.',
		],
		// The category label has no letters or digits.
		'It has no letter or digit, so it looks like a placeholder rather than a real label.' => [
			'Sie enthält weder Buchstaben noch Ziffern',
		],
		// The policy checks the final filename.
		'This policy applies only to writes through this MCP connector. It checks the final file name and its last extension, not the file content. Other clients and WebDAV are outside its scope. With the policy active, a trailing dot or whitespace, a backslash, a colon in the name or a non-ASCII extension is refused. Names such as .env and .gitignore count as having no extension: listing env does not allow .env; use the option for files without an extension.' => [
			'Sie prüft den endgültigen Dateinamen',
		],
		// The row may have been partially stored.
		'Tables did not confirm the new row: it may not have been saved, or may have been saved in part. Check the table or view in Tables before repeating, since repeating can make a second row.' => [
			'Sie wurde vielleicht nicht oder nur teilweise gespeichert.',
		],
		// The row change may have been partially stored.
		'Tables did not confirm the change of row %s: it may not have been saved, or may have been saved in part. Read the row again with tables_list_rows if you can, before repeating.' => [
			'Sie wurde vielleicht nicht oder nur teilweise gespeichert.',
		],
		// The question disappears.
		'The question is deleted logically: it disappears from the form and later questions move up. There is no restore through MCP or the API used.' => [
			'Sie verschwindet aus dem Formular',
		],
		// The responses are neither counted nor read.
		'Answers may exist. They are not counted or read here; they stay stored but orphaned, and results or exports may no longer show them as before.' => [
			'Sie werden hier weder gezählt noch gelesen',
		],
		// The level belongs to the invitation or request.
		'This invitation or request is still pending: its level can only change after it is accepted.' => [
			'Ihre Stufe kann sich erst nach der Annahme ändern.',
		],
		// The subscribed calendars are read-only.
		'calendar.read now also includes subscribed calendars, read-only and treated as untrusted data.' => [
			'Sie sind schreibgeschützt',
		],
		// The restrictions remain effective.
		'You can save denials now. They will still apply when the user can access this module.' => [
			'Sie bleiben wirksam',
		],
		// The use of the tool also records an audit entry.
		'Writes require confirmation by default. A policy allows the selected operation to run immediately for the listed users or groups, subject to their existing permissions. Prompt injection can trigger an eligible write. Each use sends a warning to the server log. It also sends an entry to the audit log, kept only when the Auditing / Logging app is enabled and the server log accepts the Info level for it.' => [
			'Sie sendet auch einen Eintrag an das Audit-Protokoll',
		],
		// The UID is kept as supplied.
		'The UID “%s” is not a UUID, so it may not be unique. It is kept as it is.' => [
			'Sie wird unverändert übernommen.',
		],
		// The list does not compute effective access.
		'This list shows direct shares and applications you can see. It does not calculate effective access.' => [
			'Sie berechnet keine effektiven Zugriffsrechte.',
		],
		// The relationship belongs to the other rows.
		'Other rows are related to this row. Their relation will lead to a row that no longer exists.' => [
			'Ihre Beziehung führt dann zu einer Zeile',
		],
		// The relation columns point to the view.
		'Relation columns take their rows from this view. They will lead to a view that no longer exists.' => [
			'Sie führen dann zu einer Ansicht',
		],
		// The row still exists.
		'Tables did not delete row %s: it is still there.' => [
			'Sie ist noch vorhanden.',
		],
		// The view still exists.
		'Tables did not delete view %s: it is still there, but it may have lost its shares or its place in applications. Check it in Tables.' => [
			'Sie ist noch vorhanden,',
		],
		// The message is outside the first message’s account or folder.
		'It is not in the same account and folder as the first message of the list.' => [
			'Sie ist nicht im selben Konto und Ordner',
		],
		// The rows of the file may already be in the table.
		'The file, the table or its rows changed since the plan, so nothing was imported and this is the new plan. If this file was already sent, check the table first: its rows may be there.' => [
			'Ihre Zeilen sind vielleicht schon da.',
		],
		// The value belongs to the line of the file.
		'Its only value is a zero or a no, and Tables takes such a line for an empty one.' => [
			'Ihr einziger Wert ist eine Null',
		],
		// The line only has values in ignored columns.
		'It only has values in columns that are ignored.' => [
			'Sie enthält nur Werte in Spalten',
		],
		// The line or lines do not enter.
		'_%d line only has values in ignored columns, so it does not enter but counts toward the limit of rows._::_%d lines only have values in ignored columns, so they do not enter but count toward the limit of rows._' => [
			'Sie wird nicht übernommen', 'Sie werden nicht übernommen',
		],
	];

	/** @return void Both delivery surfaces use the same translations and both plural forms follow the informal register. */
	public function testGermanCatalogUsesInformalAddress(): void {
		$root = dirname(__DIR__, 2) . '/l10n';
		$json = json_decode((string)file_get_contents($root . '/de.json'), true, 512, JSON_THROW_ON_ERROR);
		$bundle = (string)file_get_contents($root . '/de.js');
		self::assertSame(1, preg_match('/\{.*\}/s', $bundle, $matches));
		self::assertSame($json['translations'], json_decode($matches[0], true, 512, JSON_THROW_ON_ERROR));

		$unexpected = [];
		$unused = self::THIRD_PERSON;
		foreach ($json['translations'] as $key => $value) {
			foreach ((array)$value as $form => $text) {
				foreach (self::THIRD_PERSON[$key] ?? [] as $index => $phrase) {
					// An exception removes one exact third-person occurrence, never the whole translation.
					$text = preg_replace('/' . preg_quote($phrase, '/') . '/u', '', $text, 1, $count);
					if ($count !== 0) unset($unused[$key][$index]);
				}
				if (preg_match_all('/(?<![\p{L}\p{N}_])(?:Sie|Ihnen|Ihr\p{L}*)(?![\p{L}\p{N}_])/u', $text, $formal) > 0) {
					$unexpected[] = sprintf('%s [%d]: %s', $key, $form, implode(', ', $formal[0]));
				}
			}
		}
		self::assertSame([], $unexpected, 'Use informal address in de, or document a third-person pronoun precisely.');
		self::assertSame([], array_filter($unused), 'Remove third-person exceptions when their phrases change.');
	}
}
