<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Mail;

/** Native user tag catalogue and Message-ID links, shared by endpoint effect fixtures. */
final class FakeMailTags {
	/** @var array<string,list<int>> Links by actor and Message-ID. */
	public array $links = [];
	/** Native catalogue failure, distinct from a missing or foreign tag. */
	public ?\Throwable $lookupFailure = null;
	/** @var list<array{int,bool}> Native attempts. */
	public array $attempts = [];
	/** @param \ArrayObject<int,string> $journal Native call journal. */
	public function __construct(private \ArrayObject $journal) {}
	/** @param string $userId Actor. @return object Official mapper double. */
	public function mapper(string $userId): object {
		return new RecordingDouble('TagMapper', [
			'getAllTagsForUser' => fn (string $uid): array => [$this->tag(1), $this->tag(2)],
			'getTagForUser' => fn (int $id, string $uid): object => $this->lookupFailure !== null ? throw $this->lookupFailure : (in_array($id, [1, 2], true) ? $this->tag($id) : throw new \OCP\AppFramework\Db\DoesNotExistException('missing')),
			'getAllTagsForMessages' => function (array $messages, string $uid): array {
				$out = [];
				foreach ($messages as $message) { $key = (string)$message->getMessageId(); $out[$key] = array_map($this->tag(...), $this->links[$uid . ':' . $key] ?? []); }
				return $out;
			},
		], $this->journal);
	}
	/** @param object $account Native owned account. @param string $mailbox Folder. @param object $message Native selected message. @param object $tag Existing tag. @param bool $add Add or remove. @return void Native Message-ID link, without inspecting copies. */
	public function apply(object $account, string $mailbox, object $message, object $tag, bool $add): void {
		$id = (int)$tag->getId();
		$key = $account->getUserId() . ':' . $message->getMessageId();
		$current = $this->links[$key] ?? [];
		$this->links[$key] = $add ? array_values(array_unique([...$current, $id])) : array_values(array_diff($current, [$id]));
		$this->attempts[] = [$id, $add];
	}
	/** @param int $id Existing identifier. @return object Native tag entity double. */
	private function tag(int $id): object {
		return new RecordingDouble('Tag', ['getId' => static fn () => $id, 'getDisplayName' => static fn () => $id === 1 ? 'Work' : 'Later', 'getImapLabel' => static fn () => '$label' . $id, 'getColor' => static fn () => '#aabbcc'], $this->journal);
	}
}
