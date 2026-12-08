<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\ResourceScope;

/** Native owned Mail accounts for administrative enumeration, independent of MCP grants and saved scope. */
interface NativeMailAccounts {
	/**
	 * @param string $uid target native user
	 * @return list<array{id:string, name:string, email:string}> only owned accounts, with canonical decimal ids;
	 *         no credentials, endpoints, message content or message counts
	 * @throws \Throwable when native access is unavailable; never turn a failure into an empty successful list
	 */
	public function accounts(string $uid): array;

	/**
	 * @param string $uid target native owner
	 * @param string $accountId canonical decimal id of an owned native account
	 * @return list<array{id:string,accountId:string,name:string}> exact cached folders of that account; no messages or counters
	 * @throws \Throwable on native failure or inconsistent ownership/relationship
	 */
	public function folders(string $uid, string $accountId): array;
}
