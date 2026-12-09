<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Migration;

use OCA\Mcp\Access\Grants\Migration\GrantFoldRunner;
use OCA\Mcp\Access\Grants\Migration\GrantFolds;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Folds the stored grants of operations a version merged or removed, as a declared post-migration step after the
 * policy state seed: the server runs it on the upgrade itself, so no administrator needs a terminal. Each fold applies
 * once; a repeated run changes nothing. A failure fails the step before anything is written, and the next run of the
 * repair steps tries again. A fresh install runs GrantFoldInstallStep instead, which only records the folds.
 */
final class GrantFoldStep implements IRepairStep {
	/** @param GrantFoldRunner $runner the one fold command */
	public function __construct(private GrantFoldRunner $runner) {}

	/** @return string native repair step label */
	public function getName(): string {
		return 'Fold the MCP grants of merged operations';
	}

	/** @param IOutput $output native output @return void */
	public function run(IOutput $output): void {
		foreach ($this->runner->run(GrantFolds::all()) as $id) {
			$output->info('Applied grant fold ' . $id);
		}
	}
}
