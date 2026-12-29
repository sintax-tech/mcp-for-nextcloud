<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Applications;

use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState};
use OCA\Mcp\Mcp\Tools\Results\{ToolFailure, ToolResult, UncertainWriteFailure};
use OCA\Mcp\Modules\Tables\Checking\TableReferences;
use OCA\Mcp\Modules\Tables\Integration\ApplicationNative;
use OCA\Mcp\Modules\Tables\Presentation\{ApplicationMessages, TablesMessages};
use OCA\Mcp\Modules\Tables\Writing\TablesSharedGuard;

/** Rechecks the reviewed snapshot and verifies the single native attempt without retrying. */
final class ApplicationWriter {
	/**
	 * @param ApplicationPlan $plans Fresh authorized state.
	 * @param ApplicationNative $native Mutation and independent readback.
	 * @param TableReferences $references Scope for new references observed in the receipt.
	 */
	public function __construct(private ApplicationPlan $plans, private ApplicationNative $native, private TableReferences $references) {}

	/** @param array $args Validated confirmed request. @param string $uid Caller. @param string $tool Writing tool. @return array MCP outcome. */
	public function write(array $args, string $uid, string $tool): array {
		if (($args['confirm'] ?? false) !== true) throw new ToolFailure(ApplicationMessages::refused());
		PlanState::require($args);
		$prepared = $this->plans->prepare($args, $uid, $tool);
		$plan = $prepared['plan'];
		if (!PlanState::matches($plan[PlanState::ARGUMENT], $args)) {
			throw new PlanChanged(['warnings' => [['message' => ApplicationMessages::changed()]]] + $plan);
		}
		if ($plan['shared'] && ($args['confirm_shared'] ?? false) !== true) {
			return TablesSharedGuard::request($plan['target'], ApplicationMessages::shared());
		}

		try {
			$id = $this->native->write($prepared['id'], $prepared['metadata'], $prepared['nativeItems'], $uid);
			$observed = $this->native->read($id, $uid);
			if (($prepared['id'] ?? $id) !== $id || $observed['id'] !== $id || $observed['owner'] !== $prepared['owner']) {
				throw new ToolFailure(ApplicationMessages::uncertain());
			}
			$items = ApplicationItems::of($observed);
			foreach ($items as $item) $this->references->require($uid, $item['type'], $item['id']);
		} catch (\Throwable $failure) {
			throw new UncertainWriteFailure(ApplicationMessages::uncertain(), previous: $failure);
		}
		$matches = $prepared['expected'] === ApplicationPlan::settings($observed) && $items === $prepared['items']
			&& ($prepared['nativeItems'] !== null || $observed['pages'] === $prepared['existingPages']);
		return ToolResult::json(['status' => $matches ? 'applied' : 'partial',
			'application' => ['id' => $id] + ApplicationReader::metadata($observed)
				+ ['items' => array_values(array_map(ApplicationItems::present(...), $items))],
			'notes' => [...$plan['notes'], ...($matches ? [] : [ApplicationMessages::partial()])], 'notice' => TablesMessages::UNTRUSTED_NOTICE]);
	}
}
