<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Integration;

use OCA\Deck\Db\{AssignmentMapper, Card, CardMapper, Label, LabelMapper, Stack, StackMapper};
use OCA\Mcp\Access\Excluding\Cards\CardProtectionSnapshot;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/** Reads the same active lists, board labels and active/archived cards as native cloning. */
final class BoardCloneContents {
	/** Maximum card count accepted for one native board clone. */
	public const MAX_CARDS = 500;

	/** @param DeckServiceContext $services Native mappers resolved in the current caller context. */
	public function __construct(private DeckServiceContext $services) {}

	/** @param string $actor Authenticated caller. @param int $id Admitted board.
	 * @param array<string,bool> $options Approved options, or all true for read-back.
	 * @param CardProtectionSnapshot|null $protection Required source protection whenever cards are copied.
	 * @return array{lists:list<array<string,mixed>>,labels:list<array<string,mixed>>,cards:array<int,list<array<string,mixed>>>} Raw copied fields. */
	public function read(string $actor, int $id, array $options, ?CardProtectionSnapshot $protection): array {
		$this->services->assertUser($actor);
		$stacks = $this->services->get(StackMapper::class)->findAll($id);
		usort($stacks, static fn (Stack $a, Stack $b): int => [$a->getOrder() ?? 0, $a->getId()] <=> [$b->getOrder() ?? 0, $b->getId()]);
		$lists = array_map(static fn (Stack $stack): array => ['id' => (int)$stack->getId(),
			'title' => $stack->getTitle(), 'order' => $stack->getOrder()], $stacks);
		$labels = array_map(self::label(...), $this->services->get(LabelMapper::class)->findAll($id));
		usort($labels, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
		$cards = [];
		if ($options['with_cards'] && $lists !== []) {
			$ids = array_column($lists, 'id');
			$mapper = $this->services->get(CardMapper::class);
			$active = DeckActiveCards::inStacks($mapper, $ids);
			$archived = $mapper->findAllArchivedForStacks($ids);
			$count = static fn (?array $rows): int => count($rows ?? []);
			if (array_sum(array_map($count, $active)) + array_sum(array_map($count, $archived)) > self::MAX_CARDS) {
				throw new ToolFailure(Translator::t('A Deck board copy can include at most %s cards. Set with_cards: false to copy only the board structure.', [(string)self::MAX_CARDS]));
			}
			foreach ($ids as $stack) {
				$cards[$stack] = [];
				foreach (array_merge($active[$stack] ?? [], $archived[$stack] ?? []) as $card) {
					if ($protection !== null) {
						CardProtectionRead::require($actor, (int)$card->getId(), $protection);
					}
					$cards[$stack][] = $this->card($card, $options);
				}
				usort($cards[$stack], static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
			}
		}
		return ['lists' => $lists, 'labels' => $labels, 'cards' => $cards];
	}

	/** @param Label $label Native board label. @return array{id:int,title:string,color:string} Exact label values. */
	private static function label(Label $label): array {
		return ['id' => (int)$label->getId(), 'title' => $label->getTitle(), 'color' => $label->getColor()];
	}

	/** @param Card $card Native card. @param array<string,bool> $options Fields affected by the clone.
	 * @return array<string,mixed> Exact card fields, with assigned label identities translated to names. */
	private function card(Card $card, array $options): array {
		$id = (int)$card->getId();
		$labels = $options['with_labels'] ? array_map(static fn (Label $label): string => $label->getTitle(),
			$this->services->get(LabelMapper::class)->findAssignedLabelsForCard($id)) : [];
		sort($labels, SORT_STRING);
		$assignments = [];
		if ($options['with_assignments']) {
			$types = array_flip(DeckMemberBoard::types());
			foreach ($this->services->get(AssignmentMapper::class)->findAll($id) as $entry) {
				$assignments[] = ['type' => $types[$entry->getType()] ?? 'other', 'participant_id' => $entry->getParticipant()];
			}
			sort($assignments);
		}
		return ['id' => $id, 'title' => $card->getTitle(), 'description' => $card->getDescription(), 'type' => $card->getType(),
			'owner' => $card->getOwner(), 'order' => $card->getOrder(), 'archived' => $card->getArchived(),
			'due' => $options['with_due_date'] ? $card->getDuedate()?->getTimestamp() : null,
			'labels' => $labels, 'assignments' => $assignments];
	}
}
