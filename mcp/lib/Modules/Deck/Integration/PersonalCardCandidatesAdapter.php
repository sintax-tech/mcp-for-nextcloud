<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use Closure;
use InvalidArgumentException;
use Throwable;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Deck\Db\{Acl, CardMapper, StackMapper};
use OCA\Deck\NoPermissionException;
use OCA\Deck\Search\FilterStringParser;
use OCA\Deck\Service\{CardService, PermissionService};
use OCA\Mcp\Access\Excluding\Cards\{CardNativeAdmission, PersonalCardCursor};
use OCA\Mcp\Access\Excluding\Personal\{PersonalCardCandidates, PersonalCardQuery};
use OCA\Mcp\Access\ResourceScope\DeckScopeResources;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IUserSession;

/** Owner-only native Deck picker. No SQL, MCP-filtered gateway, native writes or administrative content projection. */
final class PersonalCardCandidatesAdapter implements PersonalCardCandidates, CardNativeAdmission {
	/** @param DeckServiceContext $services Caller-bound native Deck services.
	 * @param IUserSession $session Enabled personal session, checked byte for byte on every operation.
	 * @param DeckScopeResources $boards Existing native collection metadata source from SC-DK.
	 * @param PersonalCardCursor $cursors Bounded actor/query navigation state, never permission.
	 */
	public function __construct(private DeckServiceContext $services, private IUserSession $session,
		private DeckScopeResources $boards, private PersonalCardCursor $cursors = new PersonalCardCursor()) {}

	/** {@inheritDoc} */
	public function boards(string $actorId, ?string $cursor): array {
		return $this->read(fn (): array => $this->boardPage($actorId, $cursor));
	}

	/** {@inheritDoc} */
	public function page(string $actorId, PersonalCardQuery $query): array {
		return $this->read(fn (): array => $this->cardPage($actorId, $query));
	}

	/** {@inheritDoc} */
	public function describe(string $actorId, array $cardIds): array {
		return $this->read(fn (): array => $this->describeCards($actorId, $cardIds));
	}

	/** @inheritDoc */
	public function assertReadable(string $actorId, array $cardIds): void {
		$visible = $this->describe($actorId, $cardIds);
		foreach ($cardIds as $id) {
			if (!array_key_exists($id, $visible)) { throw new InvalidArgumentException('Personal card selection unavailable'); }
		}
	}

	/** @param Closure():array $read Native personal read. @return array Native owner projection only.
	 * @throws InvalidArgumentException On refused/missing/foreign input, with no account or content in the error.
	 * @throws PolicyUnavailable On indeterminate native failure, without attaching the native exception.
	 */
	private function read(Closure $read): array {
		try { return $read(); }
		catch (InvalidArgumentException|NoPermissionException|DoesNotExistException) { throw new InvalidArgumentException('Personal card selection unavailable'); }
		catch (Throwable) { throw new PolicyUnavailable('Personal card selection unavailable'); }
	}

	/** @param string $actorId Session owner. @param string|null $cursor Validated navigation token. @return array Native collection metadata page. */
	private function boardPage(string $actorId, ?string $cursor): array {
		$this->actor($actorId);
		$context = json_encode([$actorId, 'boards'], JSON_THROW_ON_ERROR);
		$state = $this->cursors->open($cursor, $context);
		// Collections are metadata: reuse the union the native Deck/SC-DK source already provides.
		$rows = $this->boards->candidates($actorId, 'deck', null)['items'];
		usort($rows, static fn (array $a, array $b): int => (int)$a['id'] <=> (int)$b['id']);
		$page = array_slice($rows, $state['offset'], 50);
		$missing = $this->boards->inaccessible($actorId, 'deck', array_column($page, 'id'));
		$items = [];
		foreach ($page as $row) {
			if (!in_array($row['id'], $missing, true)) { $items[] = ['boardId' => $row['id'], 'title' => $row['name']]; }
		}
		return ['items' => $items, 'nextCursor' => count($rows) > $state['offset'] + 50
			? $this->cursors->next($context, $state, 0, $state['offset'] + 50, null) : null];
	}

	/** @param string $actorId Session owner. @param PersonalCardQuery $query Bounded native query. @return array Personal card page only. */
	private function cardPage(string $actorId, PersonalCardQuery $query): array {
		$this->id($query->boardId);
		if ($query->pageSize < 1 || $query->pageSize > 50 || !mb_check_encoding($query->search, 'UTF-8') || mb_strlen($query->search) > 100) {
			throw new InvalidArgumentException('Invalid personal card query');
		}
		$this->actor($actorId);
		$context = json_encode([$actorId, $query->boardId, $query->search, $query->pageSize, 'stack-id-v1'], JSON_THROW_ON_ERROR);
		$state = $this->cursors->open($query->cursor, $context);
		$this->board($actorId, (int)$query->boardId);
		return $query->search === '' ? $this->stackPage($query, $state, $context) : $this->searchPage($query, $state, $context);
	}

	/** @param string $actorId Session owner. @param list<string> $cardIds Own marks to reread. @return array Reachable titles by native ID. */
	private function describeCards(string $actorId, array $cardIds): array {
		if (!array_is_list($cardIds) || count($cardIds) > 50) { throw new InvalidArgumentException('Invalid personal card selection'); }
		foreach ($cardIds as $id) { $this->id($id); }
		$this->actor($actorId);
		$out = [];
		foreach ($cardIds as $id) {
			try {
				$card = $this->services->get(CardService::class)->find((int)$id);
				$stack = $this->stack((int)$card->getStackId());
				$board = $this->board($actorId, (int)$stack->getBoardId());
				$out[$id] = ['title' => (string)$card->getTitle(), 'boardTitle' => (string)$board->getTitle()];
			} catch (NoPermissionException|DoesNotExistException) { continue; }
		}
		return $out;
	}

	/** @param PersonalCardQuery $query Valid bounded query. @param array $state Validated ID seek and card offset.
	 * @param string $context Actor/query binding. @return array One native stack's bounded card page, never all board cards.
	 */
	private function stackPage(PersonalCardQuery $query, array $state, string $context): array {
		// Deck's stack mapper has no ORDER BY. Read at most 501 metadata rows to detect overflow;
		// sort the admitted set before seeking, never paginate unordered native rows by offset.
		$stacks = $this->services->get(StackMapper::class)->findAll((int)$query->boardId, 501);
		if (count($stacks) > 500) { throw new InvalidArgumentException('Collection not available'); }
		usort($stacks, static fn ($a, $b): int => (int)$a->getId() <=> (int)$b->getId());
		$pending = array_values(array_filter($stacks, static fn ($stack): bool => $state['offset'] > 0
			? (int)$stack->getId() >= $state['stack'] : (int)$stack->getId() > $state['stack']));
		if ($pending === []) { return ['items' => [], 'nextCursor' => null]; }
		$stack = $this->stack((int)$pending[0]->getId());
		if ((int)$stack->getBoardId() !== (int)$query->boardId) { throw new InvalidArgumentException('Collection not available'); }
		// If the active stack disappeared, the next stack starts at its first card.
		$offset = (int)$stack->getId() === $state['stack'] ? $state['offset'] : 0;
		$cards = $this->services->get(CardMapper::class)->findAll((int)$stack->getId(), $query->pageSize, $offset);
		$more = count($cards) === $query->pageSize;
		return ['items' => array_map(static fn ($card): array => ['cardId' => (string)$card->getId(),
			'title' => (string)$card->getTitle(), 'stackTitle' => (string)$stack->getTitle()], $cards),
			'nextCursor' => $this->cursors->next($context, $state, (int)$stack->getId(),
				$more ? $offset + $query->pageSize : 0, null)];
	}

	/** @param PersonalCardQuery $query Valid bounded search. @param array $state Validated cursor.
	 * @param string $context Actor/query binding. @return array Native search page; timestamp ties retain the UI's limitation.
	 */
	private function searchPage(PersonalCardQuery $query, array $state, string $context): array {
		$parsed = $this->services->get(FilterStringParser::class)->parse($query->search);
		$cards = $this->services->get(CardMapper::class)->search([(int)$query->boardId], $parsed, $query->pageSize + 1, $state['stamp']);
		$more = count($cards) > $query->pageSize;
		$cards = array_slice($cards, 0, $query->pageSize);
		$items = []; $stamp = null;
		foreach ($cards as $card) {
			$stamp = (int)$card->getLastModified();
			$stack = $this->stack((int)$card->getStackId());
			if ((int)$stack->getBoardId() !== (int)$query->boardId) { throw new InvalidArgumentException('Collection not available'); }
			$items[] = ['cardId' => (string)$card->getId(), 'title' => (string)$card->getTitle(), 'stackTitle' => (string)$stack->getTitle()];
		}
		return ['items' => $items, 'nextCursor' => $more && $stamp !== null
			? $this->cursors->next($context, $state, 0, 0, $stamp) : null];
	}

	/** @param string $actor Enabled session owner. @return void No native service is resolved for a foreign actor. */
	private function actor(string $actor): void {
		$user = $this->session->getUser();
		if ($user === null || !$user->isEnabled() || $user->getUID() !== $actor) { throw new InvalidArgumentException('Personal selection unavailable'); }
		$this->services->bindUser($actor);
	}

	/** @param string $actor Session owner. @param int $id Native board ID. @return object Native board after READ and deletion checks. */
	private function board(string $actor, int $id): object {
		$board = $this->services->bindUser($actor)->find($id, false, false);
		if ((int)$board->getDeletedAt() !== 0) { throw new NoPermissionException('Permission denied'); }
		return $board;
	}

	/** @param int $id Native stack ID. @return object Native stack, only after READ and deletion checks, before card queries. */
	private function stack(int $id): object {
		$mapper = $this->services->get(StackMapper::class);
		$this->services->get(PermissionService::class)->checkPermission($mapper, $id, Acl::PERMISSION_READ);
		$stack = $mapper->find($id);
		if ((int)$stack->getDeletedAt() !== 0) { throw new NoPermissionException('Permission denied'); }
		return $stack;
	}

	/** @param mixed $id Untrusted ID from a validated query or own marks. @return void Reject before any native read. */
	private function id(mixed $id): void {
		if (!is_string($id) || preg_match('/^[1-9][0-9]*$/D', $id) !== 1 || (string)(int)$id !== $id) {
			throw new InvalidArgumentException('Invalid personal card identity');
		}
	}
}
