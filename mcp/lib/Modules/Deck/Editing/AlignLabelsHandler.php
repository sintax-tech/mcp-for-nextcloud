<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Editing;

use OCA\Mcp\Access\Grants\RenewedAdmission;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Batch\{BatchClock, BatchMessages, BatchReceipt};
use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState, WriteGate};
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, ToolResult};
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Deck\Failures\{DeckConflictException, DeckRefusalException};
use OCA\Mcp\Modules\Deck\Integration\{AlignmentBoards, LabelAlignmentLock};
use OCA\Mcp\Modules\Deck\Presentation\AlignmentText;

/** Revalidates the batch and each item before its native label write. */
final class AlignLabelsHandler {
	/** @param AlignLabelsPreview $plans Approved snapshots. @param AlignmentBoards $boards Native catalog and effects.
	 * @param RenewedAdmission $admission Fresh grant and scope. @param LabelAlignmentLock $lock Per-board write guard.
	 * @param BatchClock $clock Deadline for starting another item. */
	public function __construct(private AlignLabelsPreview $plans, private AlignmentBoards $boards,
		private RenewedAdmission $admission, private LabelAlignmentLock $lock, private BatchClock $clock) {}

	/** @param array<string,mixed> $arguments Validated selection and approval. @param string $actor Authenticated caller.
	 * @return array<string,mixed> Batch receipt or a new plan. */
	public function execute(array $arguments, string $actor): array {
		$end = $this->clock->start();
		$approved = $this->plans->prepare($arguments, $actor);
		$plan = $approved['plan'];
		if (!WriteGate::confirmed($arguments)) {
			return WriteGate::envelope(['name' => AlignLabelsPreview::TOOL], $plan);
		}
		PlanState::require($arguments);
		if (!PlanState::matches($plan[PlanState::ARGUMENT], $arguments)
			|| ($plan['requiresSharedConfirmation'] && ($arguments['confirm_shared'] ?? false) !== true)) {
			throw new PlanChanged($plan);
		}
		return $this->apply($actor, $approved, $end);
	}

	/** @param string $actor Caller. @param array<string,mixed> $approved Fresh approved batch. @param float $end Start cutoff.
	 * @return array<string,mixed> Receipt with one outcome per approved item. */
	private function apply(string $actor, array $approved, float $end): array {
		$receipt = new BatchReceipt(array_map(AlignmentText::receiptLabel(...), $approved['plan']['items']));
		$targets = $approved['targets'];
		$source = $approved['source'];
		foreach ($approved['items'] as $index => $item) {
			if (!$this->clock->allowsAnother($end)) {
				$receipt->stop(BatchMessages::timeUp());
				break;
			}
			try {
				$id = $item['board_id'];
				$keepGoing = true;
				$this->lock->run($id, function () use ($actor, $source, $id, &$targets, $item, $index, $receipt, &$keepGoing): void {
					$keepGoing = $this->write($actor, $source, $targets[$id], $item, $index, $receipt);
				});
				if (!$keepGoing) {
					break;
				}
			} catch (ToolFailure $error) {
				$receipt->failed($index, $error->getMessage());
				$receipt->stop($error->getMessage());
				break;
			} catch (PolicyUnavailable $error) {
				if ($receipt->untouched()) {
					throw $error;
				}
				$receipt->stop(Translator::t('The access policy could not be read.'));
				break;
			} catch (\Throwable) {
				$receipt->stop(Translator::t('Deck could not verify the boards. Check the labels before trying again.'));
				break;
			}
		}
		if ($approved['items'] === []) {
			$data = $receipt->toArray(['noop' => true, 'not_changed' => $approved['plan']['not_changed']]);
		} else {
			$this->redact($actor, $source['boardId'], $approved['items'], $receipt);
			$data = $receipt->toArray(['not_changed' => $approved['plan']['not_changed'], 'untrusted_content' => true]);
		}
		foreach ([BatchReceipt::APPLIED, BatchReceipt::FAILED, BatchReceipt::UNCERTAIN, BatchReceipt::NOT_ATTEMPTED] as $status) {
			foreach ($data[$status] as &$row) {
				if (isset($row['label'])) {
					$row['board_id'] = $approved['items'][$row['index']]['board_id'];
				}
			}
			unset($row);
		}
		return ToolResult::structured(ToolResult::encode($data), $data);
	}

	/** @param string $actor Caller. @param array<string,mixed> $source Original reference. @param array<string,mixed> $target Expected managed state, advanced after each verified write.
	 * @param array<string,mixed> $item Approved change. @param int $index Item position. @param BatchReceipt $receipt Item ledger.
	 * @return bool Whether later items can safely start. */
	private function write(string $actor, array $source, array &$target, array $item, int $index, BatchReceipt $receipt): bool {
		$id = $target['boardId'];
		$reference = $source['boardId'];
		if (!$this->admission->admits($actor, 'deck', 'labels', [(string)$reference, (string)$id])) {
			return self::changed($index, $receipt);
		}
		[$currentSource, $currentTarget] = $this->boards->readPair($actor, $reference, $id);
		if ($source !== $currentSource || $target !== $currentTarget) {
			return self::changed($index, $receipt);
		}
		try {
			$result = $this->boards->apply($actor, $target, $item);
		} catch (ArgumentValidationException|DeckConflictException|DeckRefusalException|ToolFailure) {
			return self::changed($index, $receipt);
		} catch (PolicyUnavailable $error) {
			throw $error;
		} catch (\Throwable) {
			return self::unverified($index, $receipt);
		}
		try {
			$actual = $this->boards->read($actor, $id, true);
			$verified = $actual === null ? null : (array_column($actual['labels'], null, 'id')[$result['id']] ?? null);
			$labels = array_column($target['labels'], null, 'id');
			if ($verified !== null && $verified['title'] === $item['title'] && $verified['color'] === $item['color']
				&& ($item['before'] === null ? !isset($labels[$verified['id']]) : $item['before']['id'] === $verified['id'])) {
				$labels[$verified['id']] = $verified;
				ksort($labels, SORT_NUMERIC);
				$target['labels'] = array_values($labels);
				$receipt->applied($index, ['label_id' => $verified['id']]);
				return true;
			}
		} catch (\Throwable) {
			// The native call ran, so a failed readback cannot establish whether it wrote.
		}
		return self::unverified($index, $receipt);
	}

	/** @param int $index Item position. @param BatchReceipt $receipt Item ledger. @return false Refused before the native write. */
	private static function changed(int $index, BatchReceipt $receipt): false {
		$message = Translator::t('A Deck board or its labels changed. Make a new plan before continuing.');
		$receipt->failed($index, $message);
		$receipt->stop($message);
		return false;
	}

	/** @param int $index Item position. @param BatchReceipt $receipt Item ledger. @return false Native effect could not be verified. */
	private static function unverified(int $index, BatchReceipt $receipt): false {
		$message = Translator::t('Deck could not verify a label change. Check the label before trying again.');
		$receipt->uncertain($index, $message);
		$receipt->stop($message);
		return false;
	}

	/** @param string $actor Caller. @param int $reference Source board. @param list<array<string,mixed>> $items Approved items.
	 * @param BatchReceipt $receipt Outcome ledger. @return void Omit names and IDs when access can no longer be verified. */
	private function redact(string $actor, int $reference, array $items, BatchReceipt $receipt): void {
		try {
			if (!$this->admission->admits($actor, 'deck', 'labels', [(string)$reference])
				|| $this->boards->read($actor, $reference, false) === null) {
				$receipt->conceal(null);
				return;
			}
			$visible = $hidden = [];
			foreach ($items as $index => $item) {
				$id = $item['board_id'];
				$visible[$id] ??= $this->boards->read($actor, $id, true) !== null;
				if (!$visible[$id]) {
					$hidden[] = $index;
				}
			}
			$receipt->conceal($hidden);
		} catch (\Throwable) {
			$receipt->conceal(null);
		}
	}
}
