<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Pptx;

use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Confirmation\WriteGate;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Files\Editing\ProtectedFileReplacement;
use OCA\Mcp\Modules\Files\Office\OfficeEditAccess;
use OCA\Mcp\Modules\Files\Presentation\OfficePptxMessages;

/**
 * Revalidates grants, plan state and presentation content on confirmation, writes once through
 * {@see ProtectedFileReplacement}, and confirms the saved presentation through {@see PptxReplaceReceipt}.
 */
final class ReplacePptxHandler {
	/**
	 * @param OfficeEditAccess $access files.edit check in addition to the registry’s files.office_edit requirement
	 * @param PptxReplacePlan $plans fresh plan and rewritten archive builder
	 * @param ProtectedFileReplacement $replacement guarded Files replacement boundary
	 * @param PptxReplaceReceipt $receipts read-back content verifier
	 */
	public function __construct(
		private OfficeEditAccess $access,
		private PptxReplacePlan $plans,
		private ProtectedFileReplacement $replacement,
		private PptxReplaceReceipt $receipts,
	) {
	}

	/**
	 * @param array<string, mixed> $arguments validated confirmed tool arguments
	 * @param string $uid authenticated actor
	 * @return array<string, mixed> verified receipt or shared-write confirmation prompt
	 * @throws ArgumentValidationException when confirm or plan_state is missing
	 * @throws PlanChanged when the presentation changed between plan and confirmation
	 * @throws ToolFailure when grants, disambiguation or Files guards refuse the write
	 */
	public function handle(array $arguments, string $uid): array {
		if (!WriteGate::confirmed($arguments)) {
			throw new ArgumentValidationException('Invalid argument: confirm', 'confirm', 'must be true');
		}
		$this->access->assertGranted($uid);
		$built = $this->plans->build($uid, $arguments);
		if ($built['ambiguous']) {
			throw new ToolFailure(OfficePptxMessages::ambiguous((int)$built['plan']['total_occurrences']));
		}
		PlanState::require($arguments);
		if (!PlanState::matches((string)$built['plan'][PlanState::ARGUMENT], $arguments)) {
			$warnings = is_array($built['plan']['warnings'] ?? null) ? array_values($built['plan']['warnings']) : [];
			$warnings[] = ['message' => OfficePptxMessages::planChanged()];
			throw new PlanChanged(['warnings' => $warnings] + $built['plan']);
		}
		$this->access->assertGranted($uid);
		$receipt = $this->replacement->replace(
			$uid,
			(string)$built['inspect']['path'],
			(string)$built['analysis']['bytes'],
			($arguments['confirm_shared'] ?? false) === true,
			(int)$built['inspect']['replaces']['fileId'],
			(string)$built['inspect']['replaces']['etag'],
		);
		if (($receipt['requiresConfirmation'] ?? false) === true) {
			return $receipt;
		}
		unset($built['analysis']['bytes']);
		return UncertainWriteFailure::after(fn (): array => $this->receipts->verify($uid, $built, $receipt));
	}
}
