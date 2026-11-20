<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Favoriting;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Confirmation\WriteGate;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Files\Presentation\FavoriteMessages;
use OCA\Mcp\Modules\Files\Reading\FavoriteSet;
use OCP\ITagManager;
use OCP\ITags;
use Throwable;

/** Revalidates the confirmed personal plan and grant, then attempts one native favorite change for that actor. */
final class SetFavoriteHandler {
	/** @param SetFavoritePlan $plans fresh admitted plan @param GrantPolicy $policy fresh opt-in grant @param ITagManager $tags per-actor native store @param FavoriteSet $favorites request cache to invalidate @param SetFavoriteReceipt $receipts honest fresh read-back */
	public function __construct(private SetFavoritePlan $plans, private GrantPolicy $policy, private ITagManager $tags,
		private FavoriteSet $favorites, private SetFavoriteReceipt $receipts) {}

	/**
	 * @param array<string,mixed> $arguments validated confirmed change with its plan_state
	 * @param string $uid authenticated actor, never the node's owner
	 * @return array<string,mixed> no-op or receipt of the single native attempt
	 * @throws ArgumentValidationException when confirmation or plan_state is missing
	 * @throws PlanChanged when the admitted identity, requested effect or current state changed
	 * @throws ToolFailure when current admission or grant is refused before the attempt
	 */
	public function handle(array $arguments, string $uid): array {
		if (!WriteGate::confirmed($arguments)) {
			throw new ArgumentValidationException('Invalid argument: confirm', 'confirm', 'must be true');
		}
		$built = $this->plans->build($uid, $arguments);
		PlanState::require($arguments);
		if (!PlanState::matches($built['plan'][PlanState::ARGUMENT], $arguments)) {
			throw new PlanChanged($built['plan'] + ['warnings' => [['message' => FavoriteMessages::planChanged()]]]);
		}
		if (!$this->policy->granted($uid, 'files', 'favorites')) { throw new ToolFailure(FavoriteMessages::notAllowed()); }
		if ($built['noop']) { return $this->receipts->after($uid, $built, null); }
		$store = $this->store($uid);
		$acknowledged = false;
		try {
			// Both pins return bool; a false or exception can follow a partial native effect, so always read back.
			$acknowledged = ($built['favorite'] ? $store->addToFavorites($built['file_id']) : $store->removeFromFavorites($built['file_id'])) === true;
		} catch (Throwable) {
			// Native errors may name private resources. The receipt uses only admitted input and a generic error.
		} finally {
			$this->favorites->forget($uid);
		}
		return $this->receipts->after($uid, $built, $acknowledged);
	}

	/**
	 * @param string $uid authenticated actor
	 * @return ITags the actor's resolved native store, before any write attempt
	 * @throws ToolFailure when the store cannot be resolved; the old favorite cache is invalidated
	 */
	private function store(string $uid): ITags {
		try {
			$store = $this->tags->load('files', [], false, $uid);
		} catch (Throwable) {
			$store = null;
		}
		if (!$store instanceof ITags) {
			$this->favorites->forget($uid);
			throw new ToolFailure(FavoriteMessages::unavailable());
		}
		return $store;
	}
}
