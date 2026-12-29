<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;
use OCA\Mcp\Platform\Text\VisibleText;

/** Shows the source, inherited access, notification audience and copy limitations before approval. */
final class BoardCloneText {
	/** Maximum number of people shown in the single recipient list. */
	private const MAX_PEOPLE = 25;

	/** @param array<string,mixed> $state Exact native source and signed effects. @param string $actor New owner.
	 * @return array<string,mixed> Display-safe plan fields and exact reusable IDs. */
	public static function plan(array $state, string $actor): array {
		$board = $state['board'];
		$contents = $state['contents'];
		$audience = $state['audience'];
		$access = array_map(static function (array $row): array {
			// The per-entry identities stay in the signature, while the plan has one recipient list.
			unset($row['acl_id'], $row['accounts']);
			return VisibleText::fields($row, ['display_name']);
		}, $audience['access']);
		$cards = array_merge([], ...array_values($contents['cards']));
		$archived = count(array_filter($cards, static fn (array $card): bool => $card['archived']));
		$people = array_values(array_filter($audience['people'], static fn (array $person): bool => $person['id'] !== $actor));
		$boardNotices = array_fill_keys($audience['board_notices'], true);
		$assignmentNotices = array_fill_keys($audience['assignment_notices'], true);
		$visiblePeople = array_map(static fn (array $person): array => VisibleText::fields($person, ['display_name']) + [
			'board_notice' => isset($boardNotices[$person['id']]),
			'assignment_notice' => isset($assignmentNotices[$person['id']]),
		], array_slice($people, 0, self::MAX_PEOPLE));
		return [
			'board' => BoardEditText::board(['id' => $board['board_id']] + $board),
			'copy_title' => VisibleText::markControls($state['identity']['title']),
			'copy_owner' => $actor,
			'lists' => BoardEditText::lists($contents['lists']),
			'label_count' => count($contents['labels']),
			'card_count' => count($cards),
			'active_card_count' => count($cards) - $archived,
			'archived_card_count' => $archived,
			'options' => $state['options'],
			'access' => $access,
			'people' => $visiblePeople,
			'people_count' => count($people),
			'original_owner_loses_access' => $board['owner'] !== $actor && !in_array($board['owner'], array_column($people, 'id'), true),
			'requiresSharedConfirmation' => $access !== [] || $board['owner'] !== $actor,
			'untrusted_content' => true,
		];
	}

	/** @param array<string,mixed> $plan Display-safe clone plan. @return string Readable and escaped confirmation. */
	public static function render(array $plan): string {
		$board = $plan['board'];
		$lists = array_map(static fn (array $list): string => PlanText::inline($list['title']) . ' (#' . $list['id'] . ')', $plan['lists']);
		$content = Translator::t('Lists: %1$s. Board labels: %2$s. Active cards: %3$s. Archived cards: %4$s.',
			[$lists === [] ? '—' : implode(', ', $lists), (string)$plan['label_count'], (string)$plan['active_card_count'], (string)$plan['archived_card_count']]);
		$options = $plan['options'];
		$optionalFields = array_values(array_filter([
			$options['with_labels'] ? Translator::t('attached labels') : null,
			$options['with_assignments'] ? Translator::t('assignments') : null,
			$options['with_due_date'] ? Translator::t('due dates') : null,
		]));
		$lines = [
			Translator::t('Deck board %1$s (#%2$s).', [PlanText::em($board['title']), (string)$board['id']]),
			Translator::t('Board owner: %1$s (%2$s).', [PlanText::inline($board['owner_name']), PlanText::inline($board['owner'])]),
			Translator::t('New board: %1$s, owned by %2$s.', [PlanText::em($plan['copy_title']), PlanText::inline($plan['copy_owner'])]),
			$content,
			Translator::t('Optional card fields copied: %s.', [$optionalFields === [] ? '—' : implode(', ', $optionalFields)]),
			Translator::t('Inherited access: %s', [$plan['access'] === [] ? '—' : "\n" . implode("\n", array_map(self::entry(...), $plan['access']))]),
			self::peopleText($plan['people'], $plan['people_count']),
			Translator::t('Deck gives copied teams access without a board share notice.'),
			Translator::t('Deck skips deleted items, comments, attachments, card dependencies, completion status, card colors and start dates.'),
			Translator::t('If copying stops partway, Deck can leave an incomplete board. Check your boards before trying again.'),
		];
		if ($plan['original_owner_loses_access']) {
			$lines[] = Translator::t('The original owner will have no access to this copy.');
		}
		if ($plan['requiresSharedConfirmation']) {
			$lines[] = Translator::t('Repeat with confirm_shared: true after explicit approval.');
		}
		return implode("\n\n", $lines);
	}

	/** @param array<string,mixed> $entry Approved inherited ACL. @return string Escaped recipient and rights. */
	private static function entry(array $entry): string {
		$type = match ($entry['type']) {
			'user' => Translator::t('User'),
			'group' => Translator::t('Group'),
			default => Translator::t('Team'),
		};
		$rights = [Translator::t('Read')];
		foreach (['edit' => Translator::t('Edit'), 'share' => Translator::t('Share'), 'manage' => Translator::t('Manage')] as $key => $label) {
			if ($entry['permissions'][$key]) {
				$rights[] = $label;
			}
		}
		return '- ' . $type . ' ' . PlanText::inline($entry['display_name']) . ' (' . PlanText::inline($entry['participant_id']) . ')'
			. ' [' . implode(', ', $rights) . ']';
	}

	/** @param list<array<string,mixed>> $people Visible portion of the eligible accounts. @param int $total Full account count.
	 * @return string One escaped list with notice types and an explicit truncation count. */
	private static function peopleText(array $people, int $total): string {
		$rows = [];
		foreach ($people as $person) {
			$name = PlanText::inline($person['display_name']) . ' (' . PlanText::inline($person['id']) . ')';
			$notices = array_filter([
				$person['board_notice'] ? Translator::t('board share notice') : null,
				$person['assignment_notice'] ? Translator::t('card assignment notice') : null,
			]);
			$rows[] = '- ' . $name . ($notices === [] ? '' : ' — ' . implode(', ', $notices));
		}
		if (count($people) < $total) {
			$rows[] = Translator::t('Showing %1$s of %2$s people.', [(string)count($people), (string)$total]);
		}
		return Translator::t('People gaining access: %s', [$rows === [] ? '—' : "\n" . implode("\n", $rows)]);
	}
}
