<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Modules\Tables\Writing\RowWriteTarget;

/** Finds the parser and the validator Tables has for each column an import fills. */
final class ImportValues {
	/** @param TablesServices $services native readers */
	public function __construct(private TablesServices $services) {
	}

	/**
	 * @param RowWriteTarget $target table
	 * @param array<int, int> $matched ids of the columns the file fills
	 * @param string $userId authenticated user UID
	 * @return array<int, ImportCellValue> by column id
	 */
	public function of(RowWriteTarget $target, array $matched, string $userId): array {
		$mapper = $this->services->columnMapper($userId);
		$helper = $this->services->columnsHelper($userId);
		return TablesCalls::run(static function () use ($mapper, $helper, $target, $matched, $userId): array {
			$values = [];
			foreach ((array)$mapper->findAll(array_values($matched)) as $entity) {
				$id = (int)$entity->getId();
				$values[$id] = new ImportCellValue($entity, $target->columns[$id], $helper->getColumnBusinessObject($entity), $target->tableId, $userId);
			}
			return $values;
		});
	}
}
