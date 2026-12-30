<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Test-only shapes of the four Horde IMAP classes the Mail message tools build or read by name. In a
 * Nextcloud server they come from the vendor tree of the Mail app; here they only record which FETCH items were asked
 * for, so a test can tell a metadata FETCH from a content FETCH. They are loaded explicitly by the tests that need
 * them, never by the autoloader.
 */
class Horde_Imap_Client {
	public const SYNC_NEWMSGSUIDS = 1;
	public const SYNC_FLAGSUIDS = 2;
	public const SYNC_VANISHEDUIDS = 4;
	/** STATUS_UIDNEXT in bytestream/Imap_Client v2.34.1, Client.php:42 (Mail 5.12.5). */
	public const STATUS_UIDNEXT = 4;

	/** STATUS item of the UIDVALIDITY, as Horde_Imap_Client 2.x numbers it. */
	public const STATUS_UIDVALIDITY = 8;
	public const STATUS_PERMFLAGS = 256;

	/** Mode of a read-only selection (EXAMINE), as Horde_Imap_Client 2.x numbers it. */
	public const OPEN_READONLY = 1;

	/** Mode of a read-write selection (SELECT), as Horde_Imap_Client 2.x numbers it. */
	public const OPEN_READWRITE = 2;

	/** FETCH items, as Horde_Imap_Client 2.x numbers them. */
	public const FETCH_ENVELOPE = 9;
	/** The flags of a message. */
	public const FETCH_FLAGS = 10;
}

/** The FETCH items of one query, recorded by name. */
class Horde_Imap_Client_Fetch_Query {
	/** @var list<string> items asked for, in order */
	public array $items = [];

	/**
	 * Records any FETCH item, such as envelope, structure, size, fullText or bodyPart.
	 *
	 * @param string $name item method called
	 * @param list<mixed> $arguments its arguments
	 * @return void
	 */
	public function __call(string $name, array $arguments): void {
		$this->items[] = $name;
	}
}

/** The UID set of one search. */
class Horde_Imap_Client_Search_Query {
	/** @var list<int> UIDs searched for */
	public array $uids = [];

	/** @param Horde_Imap_Client_Ids $ids UIDs to look for @return void */
	public function ids(Horde_Imap_Client_Ids $ids): void {
		$this->uids = $ids->ids;
	}
}

/** A UID set. */
class Horde_Imap_Client_Ids {
	/**
	 * Holds the UIDs.
	 *
	 * @param list<int> $ids UIDs
	 * @return void
	 */
	public function __construct(public array $ids) {
	}
}

/** Network and login exceptions raised by the pinned Horde clients. */
class Horde_Imap_Client_Exception extends RuntimeException {
	public const DISCONNECT = 4;
	public const SERVER_CONNECT = 11;
	public const SERVER_READERROR = 12;
	public const SERVER_READTIMEOUT = 28;
	public const SERVER_WRITEERROR = 16;
	public const LOGIN_AUTHENTICATIONFAILED = 102;
	public const LOGIN_UNAVAILABLE = 103;
	public const LOGIN_AUTHORIZATIONFAILED = 104;
	public const LOGIN_EXPIRED = 105;
}
