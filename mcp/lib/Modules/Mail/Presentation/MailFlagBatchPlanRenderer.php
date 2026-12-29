<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Presentation;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Batch\{BatchPlan, BatchReceipt};
use OCA\Mcp\Mcp\Confirmation\PlanText;

/**
 * The readable body of a plan of several messages and the extra rows of its receipt: what the list does and its folder, one line per message
 * (subject, sender, date and change, or its id when the plan carries no more) and the notes. Subjects and names are the
 * senders' text, written inert. None is cut: a line too long for the card sends the answer to the chat, which shows it whole.
 */
final class MailFlagBatchPlanRenderer {
	/** Characters kept of a subject or a sender; the Mail cache holds less. */
	private const WHOLE = 2000;

	/**
	 * @param array<string, mixed> $plan the plan of MailFlagBatchPlan
	 * @return string|null the body, or null when the plan lacks what this renderer needs
	 */
	public function render(array $plan): ?string {
		$target = $plan['target'] ?? null;
		if (!is_array($target) || !is_array($plan['items'] ?? null)) {
			return null;
		}
		$lines = [(is_string($plan['effect'] ?? null) ? PlanText::strong($plan['effect'], 400) . ' · ' : '')
			. Translator::t('Folder: %s', [isset($target['folder']) ? PlanText::inline($target['folder'], self::WHOLE) : PlanText::code((string)($target['mailboxId'] ?? ''))])
			. ' · ' . Translator::t('account %s', [isset($target['account']) ? PlanText::inline($target['account'], self::WHOLE) : PlanText::code((string)($target['accountId'] ?? ''))]),
			...BatchPlan::lines($plan, self::item(...))];
		foreach ((array)($plan['notes'] ?? []) as $note) {
			$lines[] = '- ' . PlanText::em((string)$note, 400);
		}
		return implode("\n", $lines);
	}

	/** @param array<string, mixed> $receipt a decoded batch receipt @return list<array{label:string, text:string}> what the applied messages were, and the notes */
	public static function receipt(array $receipt): array {
		if (!isset($receipt[BatchReceipt::KEY]) || !is_string($receipt['marked'] ?? null)) {
			return [];
		}
		$rows = [['label' => Translator::t('Messages'), 'text' => PlanText::inline($receipt['marked'], 400)]];
		foreach (array_filter((array)($receipt['notes'] ?? []), 'is_string') as $note) {
			$rows[] = ['label' => Translator::t('Note'), 'text' => PlanText::inline($note, 400)];
		}
		return $rows;
	}

	/** @param array<string, mixed> $item one message of the plan @return string it and its change, inert, on one line */
	private static function item(array $item): string {
		$parts = [PlanText::code((string)$item['messageId'])];
		if (isset($item['subject'])) {
			$parts = [PlanText::strong($item['subject'] === '' ? '—' : $item['subject'], self::WHOLE)];
			$sender = $item['from'] ?? null;
			if (is_array($sender)) {
				$email = (string)($sender['email'] ?? '');
				$parts[] = PlanText::inline(trim((string)($sender['name'] ?? '') . ($email === '' ? '' : ' <' . $email . '>')), self::WHOLE);
			}
			$parts[] = PlanText::inline((string)($item['date'] ?? ''));
		}
		foreach ($item['changes'] as $change) {
			$parts[] = ($change['from'] === null ? '?' : PlanText::inline($change['from'])) . ' → ' . PlanText::strong($change['to']);
		}
		foreach ($item['unchanged'] as $same) {
			$parts[] = Translator::t('Already %s; left as it is', [PlanText::inline($same['state'])]);
		}
		return implode(' · ', array_filter($parts, static fn (string $part): bool => $part !== ''));
	}
}
