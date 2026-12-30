<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Mail;

/** Mutable cache fields belong to the entity, so a clone can be changed before it is persisted. */
final class FakeMailCachedMessage {
	/** @var list<object> Tags of the native message entity. */
	public array $tags = [];

	/** @param list<object> $tags Tags to persist. */
	public function setTags(array $tags): void {
		$this->tags = $tags;
	}

	/** @return void Mark the native entity clean before a tag-only update. */
	public function resetUpdatedFields(): void {
		$this->journal[] = 'Message::resetUpdatedFields';
	}

	/**
	 * @param int $id Cache row ID.
	 * @param array<string, int|bool> $fields Mutable fields of the cached message.
	 * @param RecordingDouble $readers Immutable message data.
	 * @param \ArrayObject<int, string> $journal Shared call journal.
	 */
	public function __construct(
		private int $id,
		private array $fields,
		private RecordingDouble $readers,
		private \ArrayObject $journal,
	) {}

	/** @return int Identity of the row to persist. */
	public function id(): int {
		return $this->id;
	}

	/** @return array<string, int|bool> Fields persisted by the cache mapper. */
	public function cacheFields(): array {
		return $this->fields;
	}

	/** @param string $name Native method. @param list<mixed> $arguments Arguments. @return mixed Method result. */
	public function __call(string $name, array $arguments): mixed {
		$field = match ($name) {
			'getUid', 'setUid' => 'uid',
			'getMailboxId', 'setMailboxId' => 'mailboxId',
			'getFlagSeen' => 'seen',
			'getFlagFlagged' => 'flagged',
			'getFlagAnswered' => 'answered',
			'setFlag' => $arguments[0],
			default => null,
		};
		if ($field === null) {
			return $this->readers->$name(...$arguments);
		}
		$this->journal[] = 'Message::' . $name;
		if (str_starts_with($name, 'get')) {
			return $this->fields[$field];
		}
		$this->fields[$field] = $name === 'setFlag' ? $arguments[1] : $arguments[0];
		return null;
	}
}
