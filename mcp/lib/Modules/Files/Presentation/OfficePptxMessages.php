<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Modules\Files\Backups\BackupMessages;
use OCA\Mcp\Modules\Files\Office\OfficeRefusal;

/** Tool descriptions, parameter descriptions and translated messages for PPTX text replacement. */
final class OfficePptxMessages {
	/** @return string input refusal */
	public static function invalidText(): string {
		return Translator::t('PPTX search must be 1 to 16384 bytes and replacement at most 65536 bytes, without line breaks or tabs.');
	}

	/** @return string occurrence ceiling refusal */
	public static function tooManyOccurrences(): string {
		return Translator::t('PPTX search exceeds 100 occurrences; narrow the search or select a slide.');
	}

	/** @return string translated editing refusal */
	public static function invalidXmlText(): string {
		return Translator::t('The search or replacement contains a character forbidden by XML 1.0.');
	}

	/** @return string translated editing refusal */
	public static function editTooLarge(): string {
		return Translator::t('This presentation part exceeds the safe editing size or node limit.');
	}

	/** @return string refusal when the editable XML and stored archive exceed the joint memory budget */
	public static function archiveXmlTooLarge(): string {
		return Translator::t('This presentation has too much slide or notes XML for its file size to be edited safely.')
			. ' ' . self::archiveXmlAdvice();
	}

	/** @return string alternative when narrowing the search cannot help */
	private static function archiveXmlAdvice(): string {
		return Translator::t('Reduce embedded media or use the Nextcloud editor.');
	}

	/** @param int $slide presentation-order number @param bool $notes whether scanning notes @param bool $filtered explicit slide filter @return string contextual refusal */
	public static function scanArchiveXmlTooLarge(int $slide, bool $notes, bool $filtered): string {
		$message = $notes
			? Translator::t('Speaker notes for slide %s exceed the safe XML limit for this file size.', [(string)$slide])
			: Translator::t('Slide %s exceeds the safe XML limit for this file size.', [(string)$slide]);
		if (!$filtered) {
			$message .= ' ' . Translator::t('Specify a slide to narrow the search.');
		}
		if ($notes) {
			return $message . ' ' . Translator::t('Search without notes to edit only the slide.');
		}
		return $filtered ? $message . ' ' . self::archiveXmlAdvice() : $message;
	}

	/** @param int $slide presentation-order number @param bool $notes whether scanning notes @return string contextual refusal */
	public static function scanPartTooLarge(int $slide, bool $notes, bool $filtered): string {
		if ($filtered) {
			return $notes
				? Translator::t('Speaker notes for slide %s cannot be edited safely because they exceed the XML limit.', [(string)$slide])
				: Translator::t('Slide %s cannot be edited safely because it exceeds the XML limit.', [(string)$slide]);
		}
		return $notes
			? Translator::t('Speaker notes for slide %s exceed the safe XML limit. Search without notes or select another slide.', [(string)$slide])
			: Translator::t('Slide %s exceeds the safe XML limit. Specify another slide to narrow the search.', [(string)$slide]);
	}

	/** @param bool $filtered selected slide @param bool $isNotes whether the budget was exceeded on a notes part @return string refusal for the total search budget */
	public static function scanTotalTooLarge(bool $filtered, bool $isNotes): string {
		if ($filtered) {
			return $isNotes
				? Translator::t('The total XML search budget was exceeded. Search without notes to edit only the slide.')
				: Translator::t('The total XML search budget was exceeded. The selected slide cannot be edited safely.');
		}
		return $isNotes
			? Translator::t('The total XML search budget was exceeded. Specify a slide to narrow the search or search without notes.')
			: Translator::t('The total XML search budget was exceeded. Specify a slide to narrow the search.');
	}

	/** @param int $slide presentation-order number @param bool $notes notes location @param bool $filtered explicit slide filter @return string contextual refusal */
	public static function scanSegmentsTooMany(int $slide, bool $notes, bool $filtered): string {
		$message = $notes
			? Translator::t('Speaker notes for slide %s have too many text segments to edit safely.', [(string)$slide])
			: Translator::t('Slide %s has too many text segments to edit safely.', [(string)$slide]);
		return $message . self::scanScopeAdvice($notes, $filtered);
	}

	/** @param int $slide presentation-order number @param bool $notes notes location @param bool $filtered explicit slide filter @return string contextual refusal */
	public static function scanParagraphsTooMany(int $slide, bool $notes, bool $filtered): string {
		$message = $notes
			? Translator::t('The total paragraph limit for this search was exceeded in the speaker notes for slide %s.', [(string)$slide])
			: Translator::t('The total paragraph limit for this search was exceeded on slide %s.', [(string)$slide]);
		return $message . self::scanScopeAdvice($notes, $filtered);
	}

	/** @param bool $notes notes location @param bool $filtered explicit slide filter @return string optional scope advice */
	private static function scanScopeAdvice(bool $notes, bool $filtered): string {
		if (!$filtered) {
			return ' ' . Translator::t('Specify a slide to narrow the search.');
		}
		return $notes ? ' ' . Translator::t('Search without notes to edit only the slide.') : '';
	}

	/** @param bool $ambiguous whether the plan lists multiple matches @return string warning about compatibility variants */
	public static function alternateShapeWarning(bool $ambiguous): string {
		return $ambiguous
			? Translator::t('These matches include compatibility variants. Each edit changes only the selected occurrence. Other variants may still show the original text.')
			: Translator::t('This match is in a compatibility variant. Only the selected variant is edited. Other variants may still show the original text.');
	}

	/** @return string translated editing refusal */
	public static function crossesInline(): string {
		return Translator::t('The search text crosses a tab or line break and cannot be replaced in one step.');
	}

	/** @return string translated editing refusal */
	public static function tableUnsupported(): string {
		return Translator::t('The text occurs only in a table; editing table text is not supported in this version.');
	}

	/** @return string translated editing refusal */
	public static function verificationFailed(): string {
		return Translator::t('The edited presentation could not be verified before writing. Nothing was changed.');
	}

	/** @return string refusal for nested shapes or element children in DrawingML text */
	public static function unexpectedStructure(): string {
		return Translator::t('This presentation has an unexpected slide structure and cannot be edited.');
	}

	/** Static messages only. */
	private function __construct() {
	}

	/** @return string description of files_office_pptx_replace */
	public static function replaceTool(): string {
		return 'Replace one text passage in a PowerPoint presentation (.pptx or .pptm) inside slide shapes, and optionally speaker notes, preserving formatting, layouts, masters, themes and media. Requires both files.office_edit and files.edit grants and files_versions. Pre-write copies follow the administrator MCP backup setting.';
	}

	/** @return string description of the find parameter */
	public static function find(): string {
		return 'Exact text passage to locate inside a single paragraph of a slide shape (must not cross a paragraph or field)';
	}

	/** @return string description of the replace parameter */
	public static function replace(): string {
		return 'Replacement text written in place of the matched passage, keeping the formatting of the first matched run';
	}

	/** @return string description of the slide parameter */
	public static function slide(): string {
		return 'Optional 1-based slide number in presentation order; omit to search every slide';
	}

	/** @return string description of the occurrence parameter */
	public static function occurrence(): string {
		return 'Optional 1-based occurrence index to replace when the text appears more than once';
	}

	/** @return string description of the notes parameter */
	public static function notes(): string {
		return 'When true, also search speaker notes of slides (excluding slide number, date, header and footer placeholders)';
	}

	/** @return string refusal when files.office_edit is missing */
	public static function officeEditGrantRequired(): string {
		return Translator::t('Editing Office documents requires the files.office_edit grant.');
	}

	/** @return string refusal when files.edit is missing */
	public static function editGrantRequired(): string {
		return Translator::t('Editing Office documents also requires the files.edit grant.');
	}

	/** @return string refusal when the target is not a valid PPTX presentation */
	public static function notPptx(): string {
		return Translator::t('This file is not a supported PowerPoint presentation (.pptx).');
	}

	/** @return string refusal for ISO Strict presentations */
	public static function strictPresentation(): string {
		return Translator::t('Strict PowerPoint presentations cannot be edited. Save a copy in the standard PowerPoint Presentation format (.pptx) and try again.');
	}

	/** @return string refusal when the package is digitally signed */
	public static function signed(): string {
		return Translator::t('This presentation is digitally signed; editing it would invalidate the signature.');
	}

	/**
	 * @param OfficeRefusal $error the package refusal
	 * @return string translated refusal for the package failure
	 */
	public static function refusal(OfficeRefusal $error): string {
		if ($error->detail === OfficeRefusal::COMPATIBILITY) {
			return Translator::t('This presentation uses markup compatibility in its package relationships and cannot be edited.');
		}
		return match ($error->reason) {
			OfficeRefusal::ENCRYPTED => Translator::t('This presentation is encrypted or password-protected and cannot be edited.'),
			OfficeRefusal::TOO_LARGE => Translator::t('This presentation exceeds the Office size ceiling and cannot be edited here.'),
			OfficeRefusal::DTD => Translator::t('This presentation contains an unsafe XML declaration and was refused.'),
			default => Translator::t('This presentation is malformed or missing required parts and cannot be edited.'),
		};
	}

	/** @return string refusal when find or replace is not valid UTF-8 */
	public static function invalidUtf8(): string {
		return Translator::t('The search or replacement text is not valid UTF-8.');
	}

	/** @return string refusal when the search text crosses a paragraph boundary */
	public static function crossesParagraph(): string {
		return Translator::t('The search text crosses a paragraph boundary and cannot be replaced in one step.');
	}

	/** @return string refusal when the search text enters or crosses a field */
	public static function crossesField(): string {
		return Translator::t('The search text touches a dynamic field and cannot be replaced safely.');
	}

	/** @return string refusal when no occurrence was found */
	public static function notFound(): string {
		return Translator::t('The text was not found in the presentation.');
	}

	/**
	 * @param int $slide requested 1-based slide number
	 * @param int $total number of slides in the presentation
	 * @return string refusal when slide is out of range
	 */
	public static function slideOutOfRange(int $slide, int $total): string {
		return Translator::t('Slide %s does not exist; this presentation has %s slides.', [(string)$slide, (string)$total]);
	}

	/**
	 * @param int $occurrence requested 1-based occurrence index
	 * @param int $total number of occurrences found
	 * @return string refusal when occurrence is out of range
	 */
	public static function occurrenceOutOfRange(int $occurrence, int $total): string {
		return Translator::t('Occurrence %s does not exist; found %s occurrences.', [(string)$occurrence, (string)$total]);
	}

	/**
	 * @param int $count number of occurrences found
	 * @return string plan message asking the user to pick one occurrence
	 */
	public static function chooseOccurrence(int $count): string {
		return Translator::t('Found %s occurrences. Nothing was changed. Ask the user which occurrence to replace and call again with the chosen occurrence number.', [(string)$count]);
	}

	/**
	 * @param int $count number of occurrences found
	 * @return string confirmed-call refusal when occurrence was omitted
	 */
	public static function ambiguous(int $count): string {
		return Translator::t('Found %s occurrences; specify the occurrence number before confirming.', [(string)$count]);
	}

	/** @return string warning when the presentation contains macros */
	public static function macrosPreserved(): string {
		return Translator::t('This presentation contains macros; they are preserved unchanged.');
	}

	/** @return string plan closing message for an unambiguous PPTX replacement */
	public static function planReplace(): string {
		return Translator::t('Nothing was changed. Show this plan to the user, ask whether they want it done, and only then repeat the same call with confirm: true and the plan_state of this plan.');
	}

	/** @return string warning when the presentation changed between plan and confirmation */
	public static function planChanged(): string {
		return Translator::t('The presentation changed since the plan was shown. Nothing was written; review the new plan before confirming.');
	}

	/** @return string confirmation message when read-back verified the replacement */
	public static function replaced(): string {
		return Translator::t('Text replaced and verified in the saved presentation.');
	}

	/**
	 * @param string $backup pre-write copy path or empty string
	 * @return string honest unconfirmed message when read-back could not confirm the new text
	 */
	public static function writeUnconfirmed(string $backup): string {
		return BackupMessages::writeUnconfirmed($backup);
	}
}
