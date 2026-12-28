<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Importing;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Contacts\Cards\ContactCard;
use OCA\Mcp\Modules\Contacts\Cards\LegacyFormat;
use OCA\Mcp\Platform\Text\VisibleText;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\Node;
use Throwable;

/** Reads the vCard of an import, or refuses it whole: what the parser and the server would not both keep never gets to a plan. */
final class CardReader {
	/** Validation level of a card the CardDAV server refuses. */
	private const REFUSED = 3;

	/** @param ContactCard $cards vCard parser */
	public function __construct(private ContactCard $cards) {
	}

	/**
	 * @param string $sent text of the call
	 * @param string $newUid UID the card receives when it has none
	 * @return ImportedCard the card, unchanged except for that UID
	 * @throws ToolFailure when the text is not exactly one whole vCard 3.0 or 4.0 with one name and a UID that is not trivial
	 */
	public function read(string $sent, string $newUid): ImportedCard {
		$text = new VCardText($sent);
		$this->assertVersion($text);
		if (count($text->values('FN')) !== 1 || trim($text->values('FN')[0]) === '') {
			throw VCardText::refused(Translator::t('it needs exactly one display name (FN)'));
		}
		$generated = $text->values('UID') === [];
		if ($generated) {
			$text->add('UID:' . $newUid);
		}
		if (count($text->values('UID')) !== 1) {
			throw VCardText::refused(Translator::t('it has more than one UID'));
		}
		self::assertUid($text->values('UID')[0]);
		[$card, $rewritten] = $this->parse($text);
		return new ImportedCard($text->text(), $card, (string)$card->UID, $generated, $rewritten);
	}

	/**
	 * @param string $uid UID as written in the card
	 * @return void
	 * @throws ToolFailure when it is empty or trivial
	 */
	private static function assertUid(string $uid): void {
		if (UidQuality::trivial($uid)) {
			throw VCardText::refused(Translator::t('its UID “%s” is empty, only digits, sequential or mostly zeros. Use a UUID, or remove the UID line to receive a new one',
				[VisibleText::markControls($uid)]));
		}
	}

	/**
	 * @param VCardText $text text of the card
	 * @return void
	 * @throws ToolFailure when the card does not declare vCard 3.0 or 4.0
	 */
	private function assertVersion(VCardText $text): void {
		$versions = array_map(trim(...), $text->values('VERSION'));
		if ($versions !== ['3.0'] && $versions !== ['4.0']) {
			throw self::oldFormat();
		}
	}

	/**
	 * @param VCardText $text text of the card
	 * @return array{0:VCard, 1:bool} the card, every property read, and whether the server will correct it
	 * @throws ToolFailure when a property was not read or the server would refuse the card
	 */
	private function parse(VCardText $text): array {
		try {
			$card = $this->cards->parse($text->text());
			$legacy = LegacyFormat::in($card);
			// The server repairs what it can before storing; the same check, on a copy, says now what it would do.
			$levels = array_column((clone $card)->validate(Node::PROFILE_CARDDAV | Node::REPAIR), 'level');
			$this->cards->displayItem($card);
		} catch (Throwable) {
			throw VCardText::refused(Translator::t('it could not be read completely'));
		}
		if ($legacy) {
			throw self::oldFormat();
		}
		if (count($card->children()) !== $text->count() || in_array(self::REFUSED, $levels, true)) {
			throw VCardText::refused(Translator::t('it could not be read completely'));
		}
		return [$card, $levels !== []];
	}

	/** @return ToolFailure the refusal of vCard 2.1 and of text in another encoding */
	private static function oldFormat(): ToolFailure {
		return VCardText::refused(Translator::t('only vCard 3.0 and 4.0 are accepted, without text in quoted-printable or another old encoding'));
	}
}
