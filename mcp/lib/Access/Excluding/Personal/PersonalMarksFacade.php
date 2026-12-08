<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Personal;

use OCA\Mcp\Access\Excluding\Cards\CardProtectionCommands;
use OCA\Mcp\Access\Excluding\Events\EventRuleCommands;
use OCA\Mcp\Access\Excluding\Facade\{FacadePage, FacadeProjection, FacadeReceipts, FacadeSession, FacadeTargets};
use OCA\Mcp\Access\Excluding\ItemProtectionSnapshotReader;

/** Session-owner boundary over the existing family commands and coherent shared read participant. */
final class PersonalMarksFacade implements PersonalMarks {
	/**
	 * @param FacadeSession $session Enabled native session admission on every public operation and native prepare.
	 * @param ItemProtectionSnapshotReader $reader Complete common policy snapshot, with no native I/O under its mutex.
	 * @param FacadeTargets $targets Exact selected-source admission outside the policy engine.
	 * @param CardProtectionCommands $cards Existing card commands, including their required revision CAS.
	 * @param EventRuleCommands $events Existing series and occurrence commands.
	 * @param FacadeReceipts $receipts Closed dispatch to the existing family undo validators.
	 */
	public function __construct(private FacadeSession $session, private ItemProtectionSnapshotReader $reader,
		private FacadeTargets $targets, private CardProtectionCommands $cards, private EventRuleCommands $events,
		private FacadeReceipts $receipts) {}

	/** {@inheritDoc} */
	public function list(string $actorId, int $page): array {
		return $this->session->personal($actorId, function (string $actor) use ($page): array {
			FacadePage::validate($page);
			return FacadePage::project($this->reader->read($actor), 'marks', $page);
		});
	}

	/** {@inheritDoc} */
	public function mark(string $actorId, string $expectedRevision, PersonalMarkTarget $target): array {
		return $this->session->personal($actorId, function (string $actor) use ($expectedRevision, $target): array {
			$this->targets->validate($actor, [$target]);
			$admit = function () use ($actor, $target): void {
				$this->session->assertPersonal($actor);
				$this->targets->contexts($actor, [$target]);
				$this->session->assertPersonal($actor);
			};
			if ($target->kind === PersonalMarkTarget::CARD) {
				return $this->cards->markPersonal($expectedRevision, $actor, $target->cardId, $admit);
			}
			return $this->events->addPersonal($expectedRevision, $actor, $target->event ?? $target->occurrence,
				$admit, $this->targets->pointer($target));
		});
	}

	/** {@inheritDoc} */
	public function unmark(string $actorId, string $expectedRevision, string $markId): array {
		return $this->session->personal($actorId, function (string $actor) use ($expectedRevision, $markId): array {
			$mark = FacadeProjection::find($this->reader->read($actor), 'marks', $markId);
			return $mark['kind'] === PersonalMarkTarget::CARD
				? $this->cards->unmarkPersonal($expectedRevision, $actor, $markId)
				: $this->events->removePersonal($expectedRevision, $actor, $markId);
		});
	}

	/** {@inheritDoc} */
	public function undo(string $actorId, string $receiptId): array {
		return $this->session->personal($actorId, fn (string $actor): array => $this->receipts->undo($actor, $receiptId, false));
	}

	/** {@inheritDoc} */
	public function status(string $actorId, array $targets): array {
		return $this->session->personal($actorId, function (string $actor) use ($targets): array {
			$contexts = $this->targets->contexts($actor, $targets);
			$this->session->assertPersonal($actor);
			return $this->reader->read($actor, $targets, $contexts)['status'];
		});
	}
}
