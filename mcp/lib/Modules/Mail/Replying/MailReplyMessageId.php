<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Replying;

/**
 * Whether a stored Message-ID is exactly one msg-id of RFC 5322 (§3.6.4, with the id-left of §4.5.4), which a reply can
 * name as it is: the Mail app goes into In-Reply-To and References with this value unchanged, and every pinned release
 * stores one `<id-left@id-right>` (Db\Message::setMessageId() through Horde_Mail_Rfc822_Identification).
 *
 * - id-left: words separated by dots, each an atom (one or more atext) or a quoted string, so dot-atom-text,
 *   quoted-string and the obsolete mix of both; an `@` or a space inside a quoted string is part of it;
 * - id-right: dot-atom-text, or a no-fold-literal in brackets, whose `@` is part of it;
 * - nothing else: no comment or folding white space, no empty atom (`a..b`), no second id, no bracket out of place, no
 *   control character (CR and LF included) and no character outside printable ASCII; at most 998 characters.
 * Nothing is extracted from a longer value or rewritten.
 */
final class MailReplyMessageId {
	/** atext of RFC 5322 §3.2.3. */
	private const ATOM = "[A-Za-z0-9!#$%&'*+\\-\\/=?^_`{|}~]+";
	/** A quoted string without folding: qtext, a space or a quoted pair of a printable character or a space. */
	private const QUOTED = '"(?:[\x21\x23-\x5B\x5D-\x7E ]|\\\\[\x21-\x7E ])*"';
	/** A no-fold-literal: dtext between brackets. */
	private const LITERAL = '\[[\x21-\x5A\x5E-\x7E]*\]';
	/** Longest line of a message (RFC 5322 §2.1.1), which one header value never exceeds. */
	private const MAX_LENGTH = 998;

	/** Static check only. */
	private function __construct() {
	}

	/**
	 * @param string $id the Message-ID of the cached message
	 * @return bool true for exactly one msg-id
	 */
	public static function isOne(string $id): bool {
		$word = '(?:' . self::ATOM . '|' . self::QUOTED . ')';
		$left = $word . '(?:\.' . $word . ')*';
		$right = '(?:' . self::ATOM . '(?:\.' . self::ATOM . ')*|' . self::LITERAL . ')';
		return strlen($id) <= self::MAX_LENGTH && preg_match('/^<' . $left . '@' . $right . '>$/D', $id) === 1;
	}
}
