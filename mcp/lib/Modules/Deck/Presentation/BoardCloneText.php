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
	/** @param array<string,mixed> $state Exact native source and signed effects. @param string $actor New owner.
	 * @return array<string,mixed> Display-safe plan fields and exact reusable IDs. */
	public static function plan(array $state, string $actor): array {
		$board = $state['board'];
		$contents = $state['contents'];
		$audience = $state['audience'];
		$access = array_map(static function (array $row): array {
			unset($row['acl_id']);
			$row['accounts'] = self::safePeople($row['accounts']);
			return VisibleText::fields($row, ['display_name']);
		}, $audience['access']);
		return [
			'board' => BoardEditText::board(['id' => $board['board_id']] + $board),
			'copy_title' => VisibleText::markControls($state['identity']['title']),
			'copy_owner' => $actor,
			'lists' => BoardEditText::lists($contents['lists']),
			'label_count' => count($contents['labels']),
			'card_count' => array_sum(array_map(count(...), $contents['cards'])),
			'options' => $state['options'],
			'access' => $access,
			'board_notices' => self::safePeople($audience['board_notices']),
			'assignment_notices' => self::safePeople($audience['assignment_notices']),
			'requiresSharedConfirmation' => $access !== [] || $board['owner'] !== $actor,
			'untrusted_content' => true,
		];
	}

	/** @param list<array{id:string,display_name:string}> $people Raw accounts.
	 * @return list<array<string,mixed>> Display names with invisible controls marked. */
	private static function safePeople(array $people): array {
		return array_map(static fn (array $person): array => VisibleText::fields($person, ['display_name']), $people);
	}

	/** @param array<string,mixed> $plan Display-safe clone plan. @return string Readable and escaped confirmation. */
	public static function render(array $plan): string {
		$board = $plan['board'];
		$lists = array_map(static fn (array $list): string => PlanText::inline($list['title']) . ' (#' . $list['id'] . ')', $plan['lists']);
		$content = Translator::t('Lists: %1$s. Board labels: %2$s. Cards to copy: %3$s.',
			[$lists === [] ? '—' : implode(', ', $lists), (string)$plan['label_count'], (string)$plan['card_count']]);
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
			Translator::t('Board share notices: %s.', [self::peopleText($plan['board_notices'])]),
			Translator::t('Card assignment notices: %s.', [self::peopleText($plan['assignment_notices'])]),
			Translator::t('Deck gives copied teams access without a board share notice.'),
			Translator::t('Deck skips deleted items, comments, attachments, card dependencies and completion status.'),
			Translator::t('If copying stops partway, Deck can leave an incomplete board. Check your boards before trying again.'),
		];
		if ($plan['requiresSharedConfirmation']) {
			$lines[] = Translator::t('Repeat with confirm_shared: true after explicit approval.');
		}
		return implode("\n\n", $lines);
	}

	/** @param array<string,mixed> $entry Approved inherited ACL. @return string Escaped recipient, rights and current members. */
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
			. ' [' . implode(', ', $rights) . '] → ' . self::peopleText($entry['accounts']);
	}

	/** @param list<array<string,mixed>> $people Current local recipients. @return string Escaped display names and exact IDs. */
	private static function peopleText(array $people): string {
		return $people === [] ? '—' : implode(', ', array_map(static fn (array $person): string =>
			PlanText::inline($person['display_name']) . ' (' . PlanText::inline($person['id']) . ')', $people));
	}
}
