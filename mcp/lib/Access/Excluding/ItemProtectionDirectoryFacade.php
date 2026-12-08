<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding;

use OCA\Mcp\Access\Excluding\Cards\CardProtectionCommands;
use OCA\Mcp\Access\Excluding\Events\{EventReferenceCommands, EventRuleCommands};
use OCA\Mcp\Access\Excluding\Facade\{FacadePage, FacadeProjection, FacadeReceipts, FacadeSession};
use OCA\Mcp\Access\Policy\PolicyUnavailable;

/** Administrative boundary returns opaque policy metadata and never opens another account's native content. */
final class ItemProtectionDirectoryFacade implements ItemProtectionDirectory {
	/**
	 * @param FacadeSession $session Enabled native administrator admission, derived from the current session.
	 * @param ItemProtectionSnapshotReader $reader Existing common reader, with one revision before global pagination.
	 * @param CardProtectionCommands $cards Existing card commands; explicit IDs do not authorize content lookup.
	 * @param EventRuleCommands $events Existing administrative series and saved-rule removal commands.
	 * @param EventReferenceCommands $references Existing atomic occurrence reference consumption, without promotion.
	 * @param FacadeReceipts $receipts Closed dispatch to family receipt validators.
	 */
	public function __construct(private FacadeSession $session, private ItemProtectionSnapshotReader $reader,
		private CardProtectionCommands $cards, private EventRuleCommands $events, private EventReferenceCommands $references,
		private FacadeReceipts $receipts) {}

	/** {@inheritDoc} */
	public function entries(int $page): array {
		return $this->session->administrative(null, function (string $admin) use ($page): array {
			FacadePage::validate($page);
			$snapshot = $this->reader->read($admin);
			$total = 0;
			foreach ($snapshot['entries'] as $entry) {
				if ($total > PHP_INT_MAX - $entry['rules']) {
					throw new PolicyUnavailable('Item protection projection unavailable');
				}
				$total += $entry['rules'];
			}
			$result = FacadePage::project($snapshot, 'entries', $page);
			return ['revision' => $result['revision'], 'entries' => $result['items'], 'totalRules' => $total,
				'page' => $result['page'], 'pageSize' => $result['pageSize'], 'hasMore' => $result['hasMore']];
		});
	}

	/** {@inheritDoc} */
	public function addAdministrativeRule(string $adminId, string $expectedRevision, AdministrativeItemRule $rule): array {
		return $this->session->administrative($adminId, fn (string $admin): array => match ($rule->kind) {
			AdministrativeItemRule::CARD => $this->cards->addAdministrative($expectedRevision, $admin, $rule->cardId),
			AdministrativeItemRule::EVENT => $this->events->addAdministrative($expectedRevision, $admin, $rule->event),
			AdministrativeItemRule::OCCURRENCE => $this->references->consume($expectedRevision, $admin, $rule->reference),
		});
	}

	/** {@inheritDoc} */
	public function remove(string $adminId, string $expectedRevision, string $entryId): array {
		return $this->session->administrative($adminId, function (string $admin) use ($expectedRevision, $entryId): array {
			$entry = FacadeProjection::find($this->reader->read($admin), 'entries', $entryId);
			return FacadeProjection::family($entry['type']) === 'card'
				? $this->cards->removeAdministrative($expectedRevision, $admin, $entryId)
				: $this->events->removeAdministrative($expectedRevision, $admin, $entryId);
		});
	}

	/** {@inheritDoc} */
	public function undo(string $adminId, string $receiptId): array {
		return $this->session->administrative($adminId, fn (string $admin): array => $this->receipts->undo($admin, $receiptId, true));
	}
}
