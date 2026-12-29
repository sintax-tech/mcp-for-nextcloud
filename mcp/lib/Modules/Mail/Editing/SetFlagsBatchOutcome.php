<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Editing;

use OCA\Mcp\Mcp\Batch\BatchReceipt;
use OCA\Mcp\Modules\Mail\Presentation\{MailFlagBatchMessages, MailFlagMessages, MailMessages};

/** What one confirmed list of messages has done so far. One instance lives for one call. */
final class SetFlagsBatchOutcome {
	/** Outcome of each message. */
	public readonly BatchReceipt $receipt;
	/** @var list<int> positions whose flags this call changed */
	private array $changed = [];
	/** @var list<int> positions that were already as asked */
	private array $already = [];
	/** Whether the change of some message cannot be told. */
	private bool $uncertain = false;
	/** Whether the Mail app could not take a change into its cache. */
	private bool $cacheBehind = false;

	/** @param MailFlagBatchFolder $folder the approved folder and the name of each message @param list<int> $ids the message ids, in request order */
	public function __construct(private MailFlagBatchFolder $folder, private array $ids) {
		$this->receipt = new BatchReceipt($folder->labels);
	}

	/** @param int $index message @param array<string, bool> $changed flags changed and read back, none when it was already as asked */
	public function applied(int $index, array $changed): void {
		if ($changed === []) {
			$this->already[] = $index;
			$this->receipt->applied($index, ['already_set' => true]);
			return;
		}
		$this->changed[] = $index;
		$this->receipt->applied($index, ['changed' => array_map(MailFlagMessages::state(...), array_keys($changed), $changed)]);
	}

	/** @param int $index message whose change cannot be told */
	public function uncertain(int $index): void {
		$this->uncertain = true;
		$this->receipt->uncertain($index, MailFlagBatchMessages::uncertain());
	}

	/** @param int $index message whose state the server did not tell, so nothing was sent for it and the list may go on */
	public function unread(int $index): void {
		$this->receipt->uncertain($index, MailFlagMessages::unread());
	}

	/** @param int $index message the server does not hold as asked @param array<string, bool> $held flags of this call read back @param array<string, bool> $missing asked flags it does not hold */
	public function diverged(int $index, array $held, array $missing): void {
		$this->uncertain = true;
		$this->receipt->uncertain($index, MailFlagBatchMessages::diverged($held, $missing));
	}

	/** @return void the server holds a change that the Mail app will only show after synchronizing */
	public function behind(): void {
		$this->cacheBehind = true;
	}

	/** @param bool $hidden whether the subjects may not be shown any more @return array<string, mixed> the receipt */
	public function toArray(bool $hidden): array {
		$conceal = $hidden && $this->folder->named;
		if ($conceal) {
			$this->receipt->conceal(null);
		}
		return $this->receipt->toArray(['marked' => MailFlagBatchMessages::marked(count($this->changed), count($this->already)),
			'changed' => $this->changed, 'already_set' => $this->already]
			// Without it, an empty list of changes would say that nothing was written.
			+ ($this->uncertain ? ['partial' => true] : [])
			+ ($this->cacheBehind ? ['notes' => [MailFlagMessages::cacheBehind()]] : [])
			// The receipt then names a message only by its position: the ids the call gave say which one it is.
			+ ($conceal ? ['message_ids' => $this->ids] : [])
			+ ($this->folder->named && !$hidden ? ['untrustedMailData' => true, 'notice' => MailMessages::UNTRUSTED_NOTICE] : []));
	}
}
