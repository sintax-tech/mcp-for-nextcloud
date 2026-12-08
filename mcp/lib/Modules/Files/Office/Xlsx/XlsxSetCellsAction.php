<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Xlsx;

/** Writes the confirmed cells of files_office_xlsx_set_cells once and reads them back. */
final class XlsxSetCellsAction {
	/** @param XlsxSetCellsHandler $handler the cell edit, planned and written by the same checks */
	public function __construct(private XlsxSetCellsHandler $handler) {
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param string $userId authenticated caller
	 * @return array<string,mixed> the receipt, or the shared-write confirmation
	 */
	public function handle(array $arguments, string $userId): array {
		return $this->handler->execute($arguments, $userId);
	}
}
