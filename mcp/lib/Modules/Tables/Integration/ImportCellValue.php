<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

use OCA\Mcp\Modules\Tables\Presentation\{ImportMessages, RowBatchMessages, RowWriteMessages};

/**
 * What the import of Tables makes of one cell, computed with the parsers and validators of its own columns and in the
 * order of ImportService::upsertRow() and RowService::create(), without writing: the plan shows this instead of what
 * the file seems to say. Every version this runs on is pinned by the hash of those two sources.
 */
final class ImportCellValue {
	private const DATES = 'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Shared\\Date';
	/** Error of the Tables validators for a value they do not take. */
	private const REFUSED = 'OCA\\Tables\\Errors\\BadRequestError';

	/** Tables stores the value. */
	public const STORED = 'stored';
	/** Tables cannot read the value, leaves the cell empty and still adds the row. */
	public const EMPTIED = 'emptied';
	/** Tables does not add the row. */
	public const REFUSES_ROW = 'refused';

	/**
	 * @param object $entity OCA\Tables\Db\Column
	 * @param array<string, mixed> $column the same column, serialized
	 * @param object $business parser and validator Tables has for the column
	 * @param int $tableId table of the column
	 * @param string $userId authenticated user UID
	 */
	public function __construct(private object $entity, private array $column, private object $business, private int $tableId, private string $userId) {
	}

	/**
	 * @param array{value:int|float|string|bool, text:string|null, date:bool} $cell cell of the file that has a value
	 * @return array{outcome:string, value:mixed, reason?:string} what happens, the value Tables keeps, and why the row is left out
	 */
	public function of(array $cell): array {
		try {
			$display = $this->display($cell);
			$value = null;
			if ($display === null) {
				return self::refused(RowWriteMessages::valueRefused());
			}
			if ($this->business->canBeParsedDisplayValue($display, $this->entity)) {
				$value = json_decode((string)$this->business->parseDisplayValue($display, $this->entity));
			}
			$limit = $this->limit($value);
			if ($limit !== null) {
				return self::refused($limit);
			}
			$this->business->validateValue($value, $this->entity, $this->userId, $this->tableId, null);
			$value = $this->business->canBeParsed($value, $this->entity)
				? json_decode((string)$this->business->parseValue($value, $this->entity), true) : null;
		} catch (\Throwable $failure) {
			return self::refused(is_a($failure, self::REFUSED) && ($this->column['textUnique'] ?? false) ? RowBatchMessages::valueTaken() : RowWriteMessages::valueRefused());
		}
		if (($this->column['mandatory'] ?? false) && !$this->fillsMandatory($value)) {
			return self::refused(RowWriteMessages::mandatoryMissing());
		}
		return ['outcome' => $value === null || $value === '' || $value === [] ? self::EMPTIED : self::STORED, 'value' => $value];
	}

	/** @param array{value:int|float|string|bool, text:string|null, date:bool} $cell cell of a line without data @return bool whether Tables counts the line as an error before it finds that out */
	public function breaks(array $cell): bool {
		return $this->display($cell) === null;
	}

	/** @param string $reason why the row is left out @return array{outcome:string, value:null, reason:string} */
	private static function refused(string $reason): array {
		return ['outcome' => self::REFUSES_ROW, 'value' => null, 'reason' => $reason];
	}

	/** @param array{value:int|float|string|bool, text:string|null, date:bool} $cell cell @return string|null the text Tables hands to its parser, null when that step fails */
	private function display(array $cell): ?string {
		$value = $cell['value'];
		$type = (string)$this->column['type'];
		$subtype = (string)$this->column['subtype'];
		if ($type === 'datetime') {
			return self::date((string)$value, match ($subtype) {
				'date' => 'Y-m-d',
				'time' => 'H:i',
				default => 'Y-m-d H:i',
			});
		}
		if ($type === 'number' && ($this->column['numberSuffix'] ?? '') === '%') {
			$factor = is_string($value) ? self::leadingNumber($value) : $value + 0;
			return $factor === null ? null : (string)($factor * 100);
		}
		if ($type === 'selection' && $subtype === 'check') {
			return $cell['text'] === null ? null : (in_array($cell['text'], ['TRUE', '1'], true) ? 'true' : 'false');
		}
		return (string)$value;
	}

	/** @param string $text cell text @return int|float|null the number PHP reads at its start, as the multiplication in Tables does */
	private static function leadingNumber(string $text): int|float|null {
		if (is_numeric($text)) {
			return $text + 0;
		}
		return preg_match('/^\s*[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?/', $text, $match) === 1 ? trim($match[0]) + 0 : null;
	}

	/** @param string $value cell value as text @param string $format format of the column @return string the date Tables reads, empty for none */
	private static function date(string $value, string $format): string {
		if (mb_strlen($value) < 3 && preg_match('/\d/', $value) !== 1) {
			return '';
		}
		if (is_numeric($value)) {
			$date = (self::DATES)::excelToDateTimeObject($value + 0);
			(self::DATES)::roundMicroseconds($date);
			return $date->format($format);
		}
		try {
			return (new \DateTimeImmutable($value))->format($format);
		} catch (\Exception) {
			return '';
		}
	}

	/** @param mixed $value parsed value @return string|null why RowService refuses it for the limits of the column */
	private function limit(mixed $value): ?string {
		$length = $this->column['textMaxLength'] ?? null;
		if ($length !== null && is_string($value) && mb_strlen($value) > $length) {
			return ImportMessages::tooLong((int)$length);
		}
		$minimum = $this->column['numberMin'] ?? null;
		$maximum = $this->column['numberMax'] ?? null;
		return is_numeric($value) && (($minimum !== null && $value < $minimum) || ($maximum !== null && $value > $maximum)) ? ImportMessages::outOfRange() : null;
	}

	/** @param mixed $value stored value @return bool whether Tables takes it for a mandatory column */
	private function fillsMandatory(mixed $value): bool {
		if ($this->column['subtype'] === 'check') {
			return true;
		}
		if ($value === null || $value === '' || $value === []) {
			return false;
		}
		return $this->column['type'] !== 'selection' || is_array($value) || (is_numeric($value) && $value > 0)
			|| !in_array($this->column['selectionDefault'] ?? null, [null, ''], true);
	}
}
