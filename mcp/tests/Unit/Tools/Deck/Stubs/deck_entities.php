<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * Test doubles for the `OCA\Deck\Db` classes.
 *
 * `nextcloud/ocp` only ships `OCP\*`, and the Deck app is never installed in this test environment,
 * so the entities and mappers the module type-hints are declared here. Base signatures mirror Deck
 * `v1.17.5`, the tag whose `appinfo/info.xml` declares `nextcloud min-version="33" max-version="33"`.
 *
 * The conditional dependentCards field mirrors Deck v1.18+; the current containers cover NC34/35; absent shapes use synthetic doubles.
 * The entities take an array of fields instead of the Deck constructor, which only makes the doubles
 * easier to build in a test; the getters return what a hydrated Deck entity would return.
 */

namespace OCA\Deck\Db;

// Acl lives in deck_acl.php, with the getters of a hydrated Deck ACL entry.

/** Marker interface the Deck permission service accepts as a mapper, see Deck `lib/Db/IPermissionMapper.php`. */
interface IPermissionMapper {
	/**
	 * @param string $userId User to check ownership for.
	 * @param int $id Entity id.
	 * @return bool True when the user owns the entity.
	 */
	public function isOwner(string $userId, int $id): bool;

	/**
	 * @param int $id Card, stack or board id.
	 * @return int|null Board the entity belongs to, null when it does not exist.
	 */
	public function findBoardId(int $id): ?int;
}

/** Board entity double. */
class Board {
	/**
	 * @param array{id?: int, title?: string, color?: string|null, archived?: bool, owner?: string, lastModified?: int, deletedAt?: int} $fields Values the getters report.
	 */
	public function __construct(private array $fields = []) {
	}

	public function getId(): int {
		return (int)($this->fields['id'] ?? 0);
	}

	public function getTitle(): string {
		return (string)($this->fields['title'] ?? '');
	}

	public function getColor(): ?string {
		return $this->fields['color'] ?? null;
	}

	public function getArchived(): bool {
		return (bool)($this->fields['archived'] ?? false);
	}

	public function getOwner(): string {
		return (string)($this->fields['owner'] ?? '');
	}

	/** @return int|null ID of a received federated board. */
	public function getExternalId(): ?int { return $this->fields['externalId'] ?? null; }

	/** @return list<Acl>|null Hydrated sharing entries. */
	public function getAcl(): ?array {
		return $this->fields['acl'] ?? null;
	}

	public function getLastModified(): int {
		return (int)($this->fields['lastModified'] ?? 0);
	}

	/** @return int When the board went to the Deck trash, 0 while it is not deleted. */
	public function getDeletedAt(): int {
		return (int)($this->fields['deletedAt'] ?? 0);
	}
}

/** Stack entity double. */
class Stack {
	public function setCards(array $cards): void { $this->fields['cards'] = $cards; }
	/**
	 * @param array{id?: int, boardId?: int, title?: string, order?: int, cards?: Card[]} $fields Values the getters report.
	 */
	public function __construct(private array $fields = []) {
	}

	public function getId(): int {
		return (int)($this->fields['id'] ?? 0);
	}

	public function getBoardId(): int {
		return (int)($this->fields['boardId'] ?? 0);
	}

	public function getTitle(): string {
		return (string)($this->fields['title'] ?? '');
	}

	public function getDeletedAt(): int {
		return (int)($this->fields['deletedAt'] ?? 0);
	}

	public function getOrder(): int {
		return (int)($this->fields['order'] ?? 0);
	}

	/**
	 * @return Card[] Cards the Deck service embeds in the stack.
	 */
	public function getCards(): array {
		return $this->fields['cards'] ?? [];
	}
}

/** Card entity double. */
class Card {
	public function getLabels(): array { return $this->fields['labels'] ?? []; }
	/** @param Label[] $labels Labels of the card, as `CardService::enrichCards()` attaches them. */
	public function setLabels(array $labels): void { $this->fields['labels'] = $labels; }
	protected ?array $dependentCards = null;
	public function getDependentCards(): ?array { return $this->fields['dependentCards'] ?? null; }
	public function setDependentCards(array $ids): void { $this->fields['dependentCards'] = $ids; }
	/**
	 * @param array{id?: int, stackId?: int, title?: string, description?: string, color?: string|null, type?: string, owner?: string, order?: int, archived?: bool, deletedAt?: int, duedate?: \DateTime|null, done?: \DateTime|null, lastModified?: int, createdAt?: int, attachmentCount?: int|null, relatedBoard?: Board|null, assignedUsers?: Assignment[]|null} $fields Values the getters report.
	 */
	public function __construct(private array $fields = []) {
	}

	public function getId(): int {
		return (int)($this->fields['id'] ?? 0);
	}

	public function getStackId(): int {
		return (int)($this->fields['stackId'] ?? 0);
	}

	public function getTitle(): string {
		return (string)($this->fields['title'] ?? '');
	}

	public function getDescription(): string {
		return (string)($this->fields['description'] ?? '');
	}

	/** @return string|null native card color; Deck stores null for a card without one */
	public function getColor(): ?string {
		return $this->fields['color'] ?? null;
	}

	/** @param string|null $color native card color, as the clone sets it before the update */
	public function setColor(?string $color): void {
		$this->fields['color'] = $color;
	}

	public function getType(): string {
		return (string)($this->fields['type'] ?? 'note');
	}

	public function getOwner(): string {
		return (string)($this->fields['owner'] ?? '');
	}

	public function getOrder(): int {
		return (int)($this->fields['order'] ?? 0);
	}

	public function getArchived(): bool {
		return (bool)($this->fields['archived'] ?? false);
	}

	public function getDeletedAt(): int {
		return (int)($this->fields['deletedAt'] ?? 0);
	}

	public function getDuedate(): ?\DateTime {
		return $this->fields['duedate'] ?? null;
	}

	public function getStartdate(): ?\DateTime {
		return $this->fields['startdate'] ?? null;
	}

	public function getDone(): ?\DateTime {
		return $this->fields['done'] ?? null;
	}

	public function getLastModified(): int {
		return (int)($this->fields['lastModified'] ?? 0);
	}

	/** @return int When `CardMapper::insert()` stored the card, as a Unix timestamp. */
	public function getCreatedAt(): int {
		return (int)($this->fields['createdAt'] ?? 0);
	}

	public function getAttachmentCount(): ?int {
		return $this->fields['attachmentCount'] ?? null;
	}

	public function getRelatedBoard(): ?Board {
		return $this->fields['relatedBoard'] ?? null;
	}

	/**
	 * Assignments the Deck embeds with the card; null until a mapper or service attaches them.
	 *
	 * @return Assignment[]|null Assignments of the card.
	 */
	public function getAssignedUsers(): ?array {
		return $this->fields['assignedUsers'] ?? null;
	}

	/**
	 * @param Assignment[] $assignments Assignments of the card, as `CardService::enrichCards()` attaches them.
	 */
	public function setAssignedUsers(array $assignments): void {
		$this->fields['assignedUsers'] = $assignments;
	}
}

/** Board mapper double. */
class BoardMapper implements IPermissionMapper {
	/** @param int $id Board identity. @param bool $withLabels Include labels.
	 * @param bool $withAcl Include sharing entries. @param bool $allowDeleted Allow deleted boards. @return Board Board record. */
	public function find(int $id, bool $withLabels = false, bool $withAcl = false, bool $allowDeleted = false): Board {
		throw new \LogicException('Stub: expected a PHPUnit mock.');
	}

	public function isOwner(string $userId, int $id): bool {
		return false;
	}

	public function findBoardId(int $id): ?int {
		return null;
	}

	/**
	 * A fresh query on the boards the user owns, the deleted ones included (Deck `lib/Db/BoardMapper.php:263`).
	 *
	 * @param string $userId Owner.
	 * @param int|null $limit Maximum number of boards.
	 * @param int|null $offset Boards to skip.
	 * @return Board[] Boards owned by the user.
	 */
	public function findAllByOwner(string $userId, ?int $limit = null, ?int $offset = null) {
		return [];
	}

	/**
	 * Every board of one user: own, shared to the user, a group or a team (Deck v1.18.5 and v1.19.0
	 * `lib/Db/BoardMapper.php` findAllForUser, lines 171 and 186).
	 *
	 * @param string $userId User whose boards are listed.
	 * @param int|null $since Only boards changed after this time.
	 * @param bool $includeArchived Whether archived boards are listed.
	 * @return Board[] Boards of the user.
	 */
	public function findAllForUser(string $userId, ?int $since = null, bool $includeArchived = true): array {
		throw new \LogicException('Stub: expected a PHPUnit mock.');
	}
}

/** Stack mapper double; signatures mirror Deck `v1.17.5` `lib/Db/StackMapper.php`. */
class StackMapper implements IPermissionMapper {
	public function findStackFromCardId(int $cardId): ?Stack { return null; }

	/** @param int $id Exact stack ID. @return Stack Native stack. */
	public function find(int $id): Stack {
		throw new \LogicException('Stub: expected a PHPUnit mock.');
	}

	/**
	 * @param string $userId User to check ownership for.
	 * @param int $id Stack id.
	 * @return bool True when the user owns the stack.
	 */
	public function isOwner(string $userId, int $id): bool {
		return false;
	}

	/**
	 * @param int $id Stack id.
	 * @return int|null Board the stack belongs to.
	 */
	public function findBoardId(int $id): ?int {
		return null;
	}

	/**
	 * @param int $boardId Board to list.
	 * @param int|null $limit Maximum number of stacks.
	 * @param int $offset Stacks to skip.
	 * @return Stack[] Stacks of the board.
	 */
	public function findAll(int $boardId, ?int $limit = null, $offset = 0): array {
		return [];
	}

	/**
	 * @param int $boardId Board to list.
	 * @param int|null $limit Maximum number of stacks.
	 * @param int $offset Stacks to skip.
	 * @return Stack[] Stacks of the board in the Deck trash (`deleted_at` not 0).
	 */
	public function findDeleted(int $boardId, ?int $limit = null, int $offset = 0): array {
		return [];
	}
}

/** Card mapper double; signatures mirror Deck `v1.17.5` `lib/Db/CardMapper.php`. */
class Attachment {}

class CardMapper implements IPermissionMapper {
	/** @param list<int> $stackIds Active list IDs. @return array<int,list<Card>> Archived cards per list. */
	public function findAllArchivedForStacks(array $stackIds): array { return []; }
	public function findAllByStack(int $stackId, ?int $limit = null, ?int $offset = null): array { return []; }
	public function findDeleted(int $boardId, ?int $limit = null, int $offset = 0): array { return []; }

	public function findDependenciesForCards(array $cardIds): array {
		throw new \RuntimeException('stub');
	}

	/**
	 * @param string $userId User to check ownership for.
	 * @param int $id Card id.
	 * @return bool True when the user owns the card.
	 */
	public function isOwner(string $userId, int $id): bool {
		return false;
	}

	/**
	 * @param int $id Card id.
	 * @return int|null Board the card belongs to.
	 */
	public function findBoardId(int $id): ?int {
		return null;
	}

	/**
	 * A fresh query on one card, deleted or not (Deck `lib/Db/CardMapper.php:116`).
	 *
	 * @param int|string $id Card id.
	 * @param bool $enhance Also read the labels and the owner.
	 * @return Card The card.
	 */
	public function find($id, bool $enhance = true): Card {
		throw new \LogicException('Stub: expected a PHPUnit mock.');
	}

	/**
	 * @param int|string $stackId Stack to list.
	 * @param int|null $limit Maximum number of cards.
	 * @param int $offset Cards to skip.
	 * @param int $since Only cards modified after this timestamp.
	 * @return Card[] Active cards of the stack.
	 */
	public function findAll($stackId, ?int $limit = null, int $offset = 0, int $since = -1) {
		return [];
	}

	/**
	 * @param int|string $stackId Stack to list.
	 * @param int|null $limit Maximum number of cards.
	 * @param int $offset Cards to skip.
	 * @return Card[] Archived cards of the stack (deleted ones are left out).
	 */
	public function findAllArchived($stackId, ?int $limit = null, int $offset = 0) {
		return [];
	}

	/**
	 * @param array<int> $stackIds Stacks whose cards are read in one query.
	 * @param int|null $limit Maximum number of cards per stack.
	 * @param int $offset Cards to skip.
	 * @param int $since Only cards modified after this timestamp.
	 * @return array<int, Card[]|null> Cards grouped by stack id; a stack without cards is null.
	 */
	public function findAllForStacks(array $stackIds, ?int $limit = null, int $offset = 0, int $since = -1): array {
		return [];
	}
}

/** Assignment entity double; signatures mirror Deck `v1.17.5` `lib/Db/Assignment.php`. */
class Assignment {
	/**
	 * @param array{id?: int, cardId?: int, participant?: string, type?: int} $fields Values the getters report.
	 */
	public function __construct(private array $fields = []) {
	}

	public function getId(): int {
		return (int)($this->fields['id'] ?? 0);
	}

	public function getCardId(): int {
		return (int)($this->fields['cardId'] ?? 0);
	}

	public function getParticipant(): string {
		return (string)($this->fields['participant'] ?? '');
	}

	public function getType(): int {
		return (int)($this->fields['type'] ?? 0);
	}

	/** A user assignment. Deck v1.17.5 stores this as 0; {@see \OCA\Mcp\Modules\Deck\Integration\CardFormatter::assignmentOf()}. */
	public const TYPE_USER = 0;
}

/** Assignment mapper double; signatures mirror Deck `v1.17.5` `lib/Db/AssignmentMapper.php`. */
class AssignmentMapper {
	/** @param int $cardId Native card. @return list<Assignment> Its stored assignments. */
	public function findAll(int $cardId): array { return []; }
	/**
	 * @param array<int> $cardIds Cards whose assignments are read in one query.
	 * @return Assignment[] Assignments of those cards.
	 */
	public function findIn(array $cardIds): array {
		return [];
	}

	/**
	 * Assignments of one participant. The real mapper does not apply the board ACL.
	 *
	 * @param string $participant the account id
	 * @param int $type assignment type, {@see Assignment::TYPE_USER} by default
	 * @return Assignment[] the rows Deck stores for that participant
	 */
	public function findByParticipant(string $participant, int $type = Assignment::TYPE_USER): array {
		return [];
	}
}

/** Label APIs verified against Deck v1.16.8–v1.19.0. */
class Label {
	public function __construct(private array $fields = []) {}
	public function getId(): int { return $this->fields['id'] ?? 0; }
	public function getBoardId(): int { return $this->fields['boardId'] ?? 0; }
	/** @return int Native association card identity. */
	public function getCardId(): int { return $this->fields['cardId'] ?? 0; }
	public function getTitle(): string { return $this->fields['title'] ?? ''; }
	public function getColor(): string { return $this->fields['color'] ?? ''; }
}
class LabelMapper {
	/** @param int $cardId Native card. @return list<Label> Its attached labels. */
	public function findAssignedLabelsForCard(int $cardId): array { return []; }
	public function findAll(int $boardId, ?int $limit = null, int $offset = 0): array {
		throw new \LogicException('Stub: expected a PHPUnit mock.');
	}
	/** One Label per card association of the board, as Deck v1.19.0 returns it. */
	public function findAssignedLabelsForBoard(int $boardId, ?int $limit = null, int $offset = 0): array {
		throw new \LogicException('Stub: expected a PHPUnit mock.');
	}
	/**
	 * One full Label per card association, `l.*` plus `card_id`, ordered by label id (Deck v1.18.5–v1.19.0).
	 *
	 * @param list<int> $cardIds Cards whose labels are read.
	 */
	public function findAssignedLabelsForCards(array $cardIds, ?int $limit = null, int $offset = 0): array {
		throw new \LogicException('Stub: expected a PHPUnit mock.');
	}
	/** @param int $id Label identity. @return int|null Native parent board. */
	public function findBoardId(int $id): ?int {
		throw new \LogicException('Stub: expected a PHPUnit mock.');
	}
}
