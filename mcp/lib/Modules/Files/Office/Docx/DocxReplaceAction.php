<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Files\Office\Docx;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Files\FilesCallContext;
use OCA\Mcp\Modules\Files\Reading\ReadableFile;
use OCA\Mcp\Modules\Files\Editing\ReplaceSource;
use OCA\Mcp\Modules\Files\Extraction\FileReadLimit;
use OCA\Mcp\Modules\Files\Office\OfficePackages;
use OCA\Mcp\Modules\Files\Office\OfficeEditAccess;
use OCA\Mcp\Platform\FileAccess\FileReplacement;
use OCP\Files\Folder;
/** Confirms one approved candidate, writes through Files once, then verifies the stored OOXML bytes. */
final class DocxReplaceAction {
	/** @param DocxReplacePlan $plans fresh candidate @param OfficeEditAccess $access grants @param FileReplacement $files protected writer @param FilesCallContext $context actor @param ReadableFile $readable resolver @param FileReadLimit $limits ceiling @param OfficePackages $packages read-back codec */
	public function __construct(private DocxReplacePlan $plans, private OfficeEditAccess $access, private FileReplacement $files, private FilesCallContext $context, private ReadableFile $readable, private FileReadLimit $limits, private OfficePackages $packages) {}
	/** @param array<string,mixed> $args confirmed arguments @param string $uid actor @return array<string,mixed> receipt */
	public function handle(array $args, string $uid): array {
		PlanState::require($args);
		$built = $this->plans->build($uid, $args);
		$plan = $built['plan'];
		if (!PlanState::matches($plan['plan_state'], $args)) { throw new PlanChanged($plan); }
		if ($built['bytes'] === null) { throw new ToolFailure(Translator::t('Choose a DOCX occurrence before confirming the edit.')); }
		$this->access->assertGranted($uid);
		$receipt = $this->files->replace($uid, $plan['path'], $built['bytes'], ($args['confirm_shared'] ?? false) === true, $plan['replaces']['fileId'], $plan['replaces']['etag']);
		// The protected writer returns the shared-write request before any backup or mutation.
		if (($receipt['requiresConfirmation'] ?? false) === true) { return ToolResult::json($receipt); }
		$verified = false;
		try {
			$verified = $this->context->run($uid, function (Folder $root) use ($plan, $built): array {
				$file = $this->readable->get($root, $plan['path']);
				$raw = ReplaceSource::read($file, min($this->limits->maxBytes(), DocxPreflight::MAX_STORED_BYTES));
				$package = $this->packages->open($raw);
				try { return ['ok' => (int)$file->getId() === $plan['replaces']['fileId'] && hash_equals(hash('sha256', $built['bytes']), hash('sha256', $raw))]; }
				finally { $package->close(); }
			})['ok'];
		} catch (\Throwable) { $verified = false; }
		return ToolResult::json($receipt + ['docx_verified' => $verified, 'docx_message' => $verified ? Translator::t('The edited DOCX was read back and confirmed.') : Translator::t('The DOCX edit could not be confirmed. Check the file before repeating the operation.')]);
	}
}
