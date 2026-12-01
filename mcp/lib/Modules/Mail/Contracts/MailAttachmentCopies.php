<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Mail\Contracts;

/** Native Mail-owned attachment copies, never the original Files nodes. */
interface MailAttachmentCopies {
	/** @param string $userId Owner. @param array<string,mixed> $file Metadata. @param string $bytes File content. @return int Positive native id. */
	public function create(string $userId, array $file, string $bytes): int;
	/** @param string $userId Owner. @param int $id Owned copy id. @param array<string,mixed> $file Metadata. @param string $bytes Expected content. @return bool Exact native copy. */
	public function verify(string $userId, int $id, array $file, string $bytes): bool;
	/** @param string $userId Owner. @param int $id Copy made by this attempt. @return void Remove through Mail only. */
	public function remove(string $userId, int $id): void;
}
