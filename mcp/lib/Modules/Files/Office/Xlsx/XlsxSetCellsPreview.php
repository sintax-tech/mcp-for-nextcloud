<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Office\Xlsx;

/** Plans files_office_xlsx_set_cells without writing anything. */
final class XlsxSetCellsPreview {
	/** @param XlsxSetCellsHandler $handler the cell edit, planned and written by the same checks */
	public function __construct(private XlsxSetCellsHandler $handler) {
	}

	/**
	 * @param array<string,mixed> $arguments validated tool arguments
	 * @param string $userId authenticated caller
	 * @return array<string,mixed> the read-only plan
	 */
	public function plan(array $arguments, string $userId): array {
		return $this->handler->plan($arguments, $userId);
	}
}
