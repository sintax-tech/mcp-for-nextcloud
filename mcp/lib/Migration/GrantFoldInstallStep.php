<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Migration;

use OCA\Mcp\Access\Grants\Migration\GrantFoldRunner;
use OCA\Mcp\Access\Grants\Migration\GrantFoldGate;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * The install side of the grant folds: the server runs the declared install steps only on a fresh install, which never
 * stored the folded operations. It records every fold as applied, so nothing is folded and no review notice speaks of
 * a policy the installation never had; an upgrade runs GrantFoldStep instead.
 */
final class GrantFoldInstallStep implements IRepairStep {
	/**
	 * @param GrantFoldRunner $runner the one fold command
	 * @param GrantFoldGate $gate registered folds and durable fresh install intent
	 */
	public function __construct(private GrantFoldRunner $runner, private GrantFoldGate $gate) {}

	/** @return string native repair step label */
	public function getName(): string {
		return 'Record the MCP grant folds of this version';
	}

	/** @param IOutput $output native output @return void */
	public function run(IOutput $output): void {
		$this->gate->rememberFreshInstall();
		$this->runner->markInstalled($this->gate->folds());
	}
}
