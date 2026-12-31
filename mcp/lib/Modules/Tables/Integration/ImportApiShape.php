<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

/**
 * The native members the import and its plan call, with the signature Tables 2.4.0 and 2.5.0 have. Their importer is the same
 * file. An older one does not leave out a column it is told to ignore, so the import stays closed there.
 */
final class ImportApiShape {
	/** Profile of {@see SchemaVersionFamily} whose importer was read. */
	public const PROFILE = '2.4.0';

	private const STATS = 'OCA\\Tables\\Model\\ImportStats';
	private const BUSINESS = 'OCA\\Tables\\Service\\ColumnTypes\\SuperBusiness';
	private const COLUMN = ['name' => 'column', 'type' => 'OCA\\Tables\\Db\\Column', 'optional' => false];
	private const VALUE = ['name' => 'value', 'type' => '', 'optional' => false];
	private const FILE = ['name' => 'filename', 'type' => 'string', 'optional' => false];
	private const USER = ['name' => 'userId', 'type' => '?string', 'optional' => true];

	/** @var list<array{0:string, 1:string, 2:list<array{name:string, type:string, optional:bool}>, 3:string}> class, method, parameters and return type */
	public const MEMBERS = [
		['OCA\\Tables\\Service\\ImportService', 'importV2', [['name' => 'userId', 'type' => 'string', 'optional' => false], ['name' => 'importType', 'type' => 'string', 'optional' => false],
			['name' => 'path', 'type' => 'string', 'optional' => false], ['name' => 'tableId', 'type' => '?int', 'optional' => false], ['name' => 'viewId', 'type' => '?int', 'optional' => false],
			['name' => 'createMissingColumns', 'type' => 'bool', 'optional' => true], ['name' => 'columnsConfig', 'type' => 'array', 'optional' => true]], 'OCA\\Tables\\Model\\ImportStats'],
		[self::STATS, '@matchingColumnsCount', [], ''], [self::STATS, '@createdColumnsCount', [], ''], [self::STATS, '@insertedRowsCount', [], ''],
		[self::STATS, '@updatedRowsCount', [], ''], [self::STATS, '@errorsParsingCount', [], ''], [self::STATS, '@errorsCount', [], ''],
		// Which rows this very call stored.
		['OCA\\Tables\\Event\\RowAddedEvent', 'getRow', [], 'OCA\\Tables\\Model\\Public\\Row'],
		['OCA\\Tables\\Model\\Public\\Row', '@tableId', [], ''], ['OCA\\Tables\\Model\\Public\\Row', '@rowId', [], ''],
		// What the plan computes each value with, as the importer does.
		['OCA\\Tables\\Db\\ColumnMapper', 'findAll', [['name' => 'id', 'type' => 'array', 'optional' => false]], 'array'],
		['OCA\\Tables\\Helper\\ColumnsHelper', 'getColumnBusinessObject', [self::COLUMN], 'OCA\\Tables\\Service\\ColumnTypes\\IColumnTypeBusiness'],
		[self::BUSINESS, 'canBeParsedDisplayValue', [self::VALUE, self::COLUMN], 'bool'],
		[self::BUSINESS, 'parseDisplayValue', [self::VALUE, self::COLUMN], 'string|false'],
		[self::BUSINESS, 'canBeParsed', [self::VALUE, self::COLUMN], 'bool'],
		[self::BUSINESS, 'parseValue', [self::VALUE, self::COLUMN], 'string|false'],
		[self::BUSINESS, 'validateValue', [['name' => 'value', 'type' => 'mixed', 'optional' => false], self::COLUMN, ['name' => 'userId', 'type' => 'string', 'optional' => false],
			['name' => 'tableId', 'type' => 'int', 'optional' => false], ['name' => 'rowId', 'type' => '?int', 'optional' => false]], 'void'],
		// The total, the newest rows, the right to read them, and who else has the table.
		['OCA\\Tables\\Db\\Row2Mapper', 'findAll', [['name' => 'showColumnIds', 'type' => 'array', 'optional' => false], ['name' => 'tableId', 'type' => 'int', 'optional' => false],
			['name' => 'limit', 'type' => '?int', 'optional' => true], ['name' => 'offset', 'type' => '?int', 'optional' => true], ['name' => 'filter', 'type' => '?array', 'optional' => true],
			['name' => 'sort', 'type' => '?array', 'optional' => true], self::USER], 'array'],
		['OCA\\Tables\\Db\\Row2', 'getId', [], '?int'], ['OCA\\Tables\\Db\\Row2', 'getCreatedBy', [], '?string'], ['OCA\\Tables\\Db\\Row2', 'getData', [], '?array'],
		['OCA\\Tables\\Service\\RowService', 'getRowsCount', [['name' => 'tableId', 'type' => 'int', 'optional' => false]], 'int'],
		['OCA\\Tables\\Service\\PermissionsService', 'canReadRowsByElementId', [['name' => 'elementId', 'type' => 'int', 'optional' => false],
			['name' => 'nodeType', 'type' => 'string', 'optional' => false], self::USER], 'bool'],
		['OCA\\Tables\\Service\\ShareService', 'findAll', [['name' => 'nodeType', 'type' => 'string', 'optional' => false],
			['name' => 'nodeId', 'type' => 'int', 'optional' => false], self::USER, ['name' => 'enhanceShares', 'type' => 'bool', 'optional' => true]], 'array'],
		['OCA\\Tables\\Db\\ContextNodeRelationMapper', 'getRelIdsForNode', [['name' => 'nodeId', 'type' => 'int', 'optional' => false], ['name' => 'nodeType', 'type' => 'int', 'optional' => false]], 'array'],
		['OCA\\Tables\\Db\\ContextNodeRelationMapper', 'findById', [['name' => 'nodeRelId', 'type' => 'int', 'optional' => false]], 'OCA\\Tables\\Db\\ContextNodeRelation'],
		['OCA\\Tables\\Db\\ContextNodeRelation', 'jsonSerialize', [], 'array'],
		['OCA\\Tables\\Db\\ContextMapper', 'findById', [['name' => 'contextId', 'type' => 'int', 'optional' => false], self::USER], 'OCA\\Tables\\Db\\Context'],
		['OCA\\Tables\\Db\\Context', 'jsonSerialize', [], 'array'],
		['OCA\\Tables\\Db\\ViewMapper', 'findAll', [['name' => 'tableId', 'type' => '?int', 'optional' => true]], 'array'],
		// The spreadsheet library Tables carries, so the plan reads the sheet the importer reads.
		['OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\IOFactory', 'createReaderForFile', [self::FILE, ['name' => 'readers', 'type' => '?array', 'optional' => true], ['name' => 'mergeArray', 'type' => 'array', 'optional' => true]], 'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Reader\\IReader2'],
		['OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Reader\\Csv', 'listWorksheetInfo', [self::FILE], 'array'],
		['OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Reader\\Xlsx', 'listWorksheetInfo', [self::FILE], 'array'],
		['OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Reader\\BaseReader', 'load', [self::FILE, ['name' => 'flags', 'type' => 'int', 'optional' => true]], 'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Spreadsheet'],
		['OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Spreadsheet', 'getActiveSheet', [], 'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Worksheet\\Worksheet'],
		['OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Spreadsheet', 'disconnectWorksheets', [], 'void'],
		['OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Worksheet\\Worksheet', 'getTitle', [], 'string'],
		['OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Reader\\Csv', 'getDelimiter', [], '?string'],
		['OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Worksheet\\Worksheet', 'getHighestRow', [['name' => 'column', 'type' => '?string', 'optional' => true]], 'int'],
		['OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Worksheet\\Worksheet', 'getHighestColumn', [['name' => 'row', 'type' => '', 'optional' => true]], 'string'],
		['OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Cell\\Coordinate', 'columnIndexFromString', [['name' => 'columnAddress', 'type' => '?string', 'optional' => false]], 'int'],
		['OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Worksheet\\Worksheet', 'getRowIterator', [['name' => 'startRow', 'type' => 'int', 'optional' => true], ['name' => 'endRow', 'type' => '?int', 'optional' => true]], 'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Worksheet\\RowIterator'],
		['OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Worksheet\\Row', 'getRowIndex', [], 'int'],
		['OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Worksheet\\Row', 'getCellIterator', [['name' => 'startColumn', 'type' => 'string', 'optional' => true], ['name' => 'endColumn', 'type' => '?string', 'optional' => true],
			['name' => 'iterateOnlyExistingCells', 'type' => 'bool', 'optional' => true]], 'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Worksheet\\RowCellIterator'],
		['OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Worksheet\\CellIterator', 'setIterateOnlyExistingCells', [['name' => 'value', 'type' => 'bool', 'optional' => false]], 'void'],
		['OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Cell\\Cell', 'getValue', [], 'mixed'],
		['OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Cell\\Cell', 'getDataType', [], 'string'],
		['OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Cell\\Cell', 'getFormattedValue', [], 'string'],
		['OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Shared\\StringHelper', 'convertEncoding', [['name' => 'textValue', 'type' => 'string', 'optional' => false], ['name' => 'to', 'type' => 'string', 'optional' => false],
			['name' => 'from', 'type' => 'string', 'optional' => false], ['name' => 'options', 'type' => '?string', 'optional' => true]], 'string'],
		['OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Shared\\Date', 'isDateTime', [['name' => 'cell', 'type' => 'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Cell\\Cell', 'optional' => false], ['name' => 'value', 'type' => 'mixed', 'optional' => true],
			['name' => 'dateWithoutTimeOkay', 'type' => 'bool', 'optional' => true]], 'bool'],
		['OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Shared\\Date', 'excelToDateTimeObject', [['name' => 'excelTimestamp', 'type' => 'int|float', 'optional' => false],
			['name' => 'timeZone', 'type' => 'DateTimeZone|string|null', 'optional' => true], ['name' => 'calendar', 'type' => '?int', 'optional' => true]], 'DateTime'],
		['OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Shared\\Date', 'roundMicroseconds', [['name' => 'dti', 'type' => 'DateTime', 'optional' => false]], 'void'],
	];

	/** Prevents construction of this fixed list. */
	private function __construct() {
	}
}
