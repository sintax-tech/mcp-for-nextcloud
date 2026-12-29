<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

/**
 * The text of a file of the app, '' when the release does not have it.
 *
 * @param string $root app root
 * @param string $path path inside the app
 * @return string the text
 */
function write_source(string $root, string $path): string {
	return is_file($root . '/' . $path) ? (string)file_get_contents($root . '/' . $path) : '';
}

/**
 * The body of a method with whitespace collapsed, '' when the class does not declare it.
 *
 * @param string $text class source
 * @param string $method method name
 * @return string the body
 */
function write_body(string $text, string $method): string {
	if (preg_match('~function ' . $method . '\([^{]*\{~', $text, $match, PREG_OFFSET_CAPTURE) !== 1) {
		return '';
	}
	$start = (int)$match[0][1] + strlen($match[0][0]);
	$depth = 1;
	for ($i = $start; $i < strlen($text) && $depth > 0; $i++) {
		$depth += $text[$i] === '{' ? 1 : ($text[$i] === '}' ? -1 : 0);
	}
	$body = (string)preg_replace('~//[^\n]*~', '', substr($text, $start, $i - $start - 1));
	return trim((string)preg_replace('~\s+~', ' ', $body));
}

/**
 * Whether a body holds every fragment, in this order.
 *
 * @param string $body collapsed body
 * @param list<string> $fragments literal fragments
 * @return bool true when they all appear in order
 */
function write_in_order(string $body, array $fragments): bool {
	$offset = 0;
	foreach ($fragments as $fragment) {
		$position = strpos($body, $fragment, $offset);
		if ($position === false) {
			return false;
		}
		$offset = $position + strlen($fragment);
	}
	return true;
}

/**
 * @param string $root Verified Tables app root.
 * @return array<string,mixed> Row behavior extracted from the native source.
 */
function extract_tables_write_facts(string $root): array {
	$type = static fn (string $class): string => write_source($root, 'lib/Service/ColumnTypes/' . $class . '.php');
	$check = $type('SelectionCheckBusiness');
	$stars = $type('NumberStarsBusiness');
	$progress = $type('NumberProgressBusiness');
	$single = $type('SelectionBusiness');
	$multi = $type('SelectionMultiBusiness');
	$usergroup = $type('UsergroupBusiness');
	$number = $type('NumberBusiness');
	$link = $type('TextLinkBusiness');
	$relation = $type('RelationBusiness');
	$rowService = write_source($root, 'lib/Service/RowService.php');
	$rowMapper = write_source($root, 'lib/Db/Row2Mapper.php');
	$create = write_body($rowService, 'create');
	$enhancer = write_body($rowService, 'enhanceWithViewDefaults');
	$updateSet = write_body($rowService, 'updateSet');
	$linkParse = write_body($link, 'parseValue');
	return [
		'checkParse' => [
			'positiveOnly' => str_contains(write_body($check, 'parseValue'), 'in_array($value, self::PATTERN_POSITIVE, true)'),
			'givesTrueOrFalse' => str_contains(write_body($check, 'parseValue'), "json_encode(\$found ? 'true' : 'false')"),
			'acceptsNull' => str_contains(write_body($check, 'canBeParsed'), 'if ($value === null) { return true; }'),
		],
		'starsParseCastsToInt' => str_contains(write_body($stars, 'parseValue'), 'json_encode((int)$value)')
			&& str_starts_with(write_body($stars, 'canBeParsed'), 'return !$value ||'),
		'progressParseCastsToInt' => str_contains(write_body($progress, 'parseValue'), 'json_encode((int)$value)')
			&& str_starts_with(write_body($progress, 'canBeParsed'), 'return !$value ||'),
		'singleParse' => str_contains(write_body($single, 'parseValue'), 'json_encode((string)$option->key())')
			|| str_contains(write_body($single, 'parseValue'), "json_encode((string)\$option['id'])") ? 'string'
			: (str_contains(write_body($single, 'parseValue'), "json_encode(\$option['id'])") ? 'integer' : 'unknown'),
		'multiParse' => [
			'nullIsEmpty' => str_contains(write_body($multi, 'parseValue'), 'if ($value === null) { return json_encode([]); }'),
			'sorts' => str_contains(write_body($multi, 'parseValue'), 'sort($result, SORT_NUMERIC);'),
		],
		'usergroupParseNullIsEmpty' => str_contains(write_body($usergroup, 'parseValue'), 'if ($value === null) { return json_encode([]); }'),
		'usergroupValidatesTeamsForTheCaller' => str_contains(write_body($usergroup, 'validateValue'), 'circleExists($userGroupEntry[\'id\'], $userId)'),
		'numberParseNullIsEmpty' => str_contains(write_body($number, 'parseValue'), "if (\$value === null) { return ''; }")
			|| str_contains(write_body($number, 'parseValue'), "if (\$value === null || \$value === '') { return ''; }"),
		'linkParse' => [
			'titlePatternBeforeJson' => write_in_order($linkParse, ["preg_match('/(.*) \\((http.*)\\)/'", 'json_decode(']),
			'keepsCompleteJson' => str_contains($linkParse, "if (isset(\$data['title']) && isset(\$data['value'])) { return json_encode(\$value); }"),
			'checksProviders' => str_contains(write_body($link, 'canBeParsed'), 'allowedProviders'),
		],
		'relationReadsTargetFirst' => $relation === '' ? null : [
			'parse' => str_contains(write_body($relation, 'parseValue'), '$relationData = $this->relationService->getRelationData($column);'),
			'validateSkipsNull' => str_starts_with(write_body($relation, 'validateValue'), "if (\$value === null || \$value === '') { return; }"),
		],
		'create' => [
			'validatesBeforeEnhancing' => write_in_order($create, ['cleanupAndValidateData(', 'enhanceWithViewDefaults(', 'row2Mapper->insert(']),
			'eventsAfterInsert' => write_in_order($create, ['row2Mapper->insert(', 'dispatchTyped(new RowAddedEvent(']),
		],
		'enhancer' => [
			'operators' => str_contains($enhancer, "if (!in_array(\$filter['operator'], ['is-equal', 'is-not-equal'])) { continue; }"),
			'skipsVisible' => str_contains($enhancer, "if (in_array(\$filter['columnId'], \$view->getColumnIds())) { continue; }"),
			'firstMatchWins' => write_in_order($enhancer, ["if (!\$data->hasColumn(\$filter['columnId'])) {", "\$data->add(\$filter['columnId'], \$this->columnsHelper->resolveSearchValue((string)\$filter['value'], \$this->userId));"]),
		],
		'updateSet' => [
			'readsAndUpdates' => write_in_order($updateSet, ['canReadRowsByElementId(', 'canUpdateRowsBy']),
			'eventAfterUpdate' => write_in_order($updateSet, ['row2Mapper->update(', 'dispatchTyped(new RowUpdatedEvent(']),
		],
		'insertWithoutTransaction' => write_body($rowMapper, 'insert') !== '' && !str_contains(write_body($rowMapper, 'insert'), 'beginTransaction'),
		'updateWithoutTransaction' => write_body($rowMapper, 'update') !== '' && !str_contains(write_body($rowMapper, 'update'), 'beginTransaction'),
		'numberLimits' => [
			'applied' => str_contains(write_body($rowService, 'validateColumnValueLimits'), '$numberMin = $column->getNumberMin();'),
			'everySubtype' => write_body($rowService, 'validateColumnValueLimits') === '' ? null
				: !str_contains(write_body($rowService, 'validateColumnValueLimits'), 'getSubtype()'),
		],
		'mappers' => [
			'numberFloats' => str_contains(write_body(write_source($root, 'lib/Db/RowCellNumberMapper.php'), 'applyDataToEntity'), '$cell->setValueWrapper((float)$data);'),
			'numberNullStaysEmpty' => str_contains(write_body(write_source($root, 'lib/Db/RowCellNumberMapper.php'), 'applyDataToEntity'),
				'if (!is_numeric($data)) { $cell->setValueWrapper(null); return; }'),
			'singleKeepsRaw' => str_contains(write_body(write_source($root, 'lib/Db/RowCellSelectionMapper.php'), 'valueToJsonDbValue'), "if (\$column->getSubtype() === '' || \$column->getSubtype() === null) { return \$value ?? ''; }"),
		],
	];
}
