<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Importing;

use OCA\Mcp\Modules\Tables\Writing\RowWriteTarget;

/** The table an import goes to, as it was at one moment. */
final readonly class ImportTarget {
	/**
	 * @param RowWriteTarget $table table and its columns within the scope of the user
	 * @param string $title title of the table, as stored
	 * @param int $total rows it has
	 * @param int $newest id of its newest row, 0 without rows
	 * @param int $run imports of this user into the table so far
	 * @param array{shared:bool, complete:bool} $audience whether others may have it
	 * @param string|null $recipients digest of who has it, null when that is unknown
	 * @param string $version installed version of Tables
	 */
	public function __construct(public RowWriteTarget $table, public string $title, public int $total, public int $newest, public int $run, public array $audience, public ?string $recipients, public string $version) {
	}

	/** @param self $before the table at an earlier moment @return bool whether the same people have it for sure: what could not be read at either moment is equal to nothing */
	public function sameAudience(self $before): bool {
		return $this->recipients !== null && [$this->table->ownedByCaller, $this->audience, $this->recipients] === [$before->table->ownedByCaller, $before->audience, $before->recipients];
	}

	/** @return array<string, mixed> everything whose change makes an approved plan another plan */
	public function state(): array {
		return ['id' => $this->table->tableId, 'title' => $this->title, 'owned' => $this->table->ownedByCaller, 'columns' => $this->table->columns, 'total' => $this->total,
			'newest' => $this->newest, 'run' => $this->run, 'audience' => $this->audience, 'recipients' => $this->recipients, 'version' => $this->version];
	}
}
