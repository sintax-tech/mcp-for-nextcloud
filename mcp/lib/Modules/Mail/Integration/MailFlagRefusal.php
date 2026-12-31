<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Integration;

use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Mail\Presentation\{MailFlagMessages, MailMessages};

/** Why the flags of a message were not changed, with nothing sent to change them, and whether that is about the message alone. */
final class MailFlagRefusal extends ToolFailure {
	/** The server no longer holds this message, or holds another one in its place. */
	public const MESSAGE = 'message';
	/** The server did not tell the state of this message, so whether it is still there is not known either. */
	public const UNREAD = 'unread';
	/** The folder is not the one the Mail cache was read from. */
	public const FOLDER = 'folder';
	/** The server lets nobody write to the folder with this account. */
	public const READ_ONLY = 'read_only';
	/** The server or the connection failed. */
	public const SERVER = 'server';

	/** @param string $about one of the constants @param string $message client-safe reason @param \Throwable|null $previous native cause */
	private function __construct(public readonly string $about, string $message, ?\Throwable $previous = null) {
		parent::__construct($message, 0, $previous);
	}

	/** @return self the server has no message at that UID */
	public static function gone(): self {
		return new self(self::MESSAGE, MailMessages::messageNotFound());
	}

	/** @return self the server has another message at that UID */
	public static function replaced(): self {
		return new self(self::MESSAGE, MailMessages::messageChanged());
	}

	/** @return self the server refused to tell the state of this message, or told only a part of it */
	public static function unread(): self {
		return new self(self::UNREAD, MailFlagMessages::unread());
	}

	/** @return self the message no longer has the state the approved plan showed, so its change was not approved */
	public static function drifted(): self {
		return new self(self::MESSAGE, MailFlagMessages::drifted());
	}

	/** @return self the UIDs of the cache may name other messages now */
	public static function folder(): self {
		return new self(self::FOLDER, MailMessages::messageChanged());
	}

	/** @return self the server opened the folder only for reading */
	public static function readOnly(): self {
		return new self(self::READ_ONLY, MailFlagMessages::readOnly());
	}

	/** @param \Throwable $previous native cause, never shown: it can carry mailbox data @return self the server failed before any change was asked */
	public static function server(\Throwable $previous): self {
		return new self(self::SERVER, MailFlagMessages::unavailable(), $previous);
	}
}
