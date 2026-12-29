<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

/**
 * The importer of Tables and the classes that read each value, by the content of their files. The plan says what the importer will
 * do with every cell, and only these sources were read to say it. A release that changes one of them keeps the import closed.
 */
final class ImportSources {
	/** @var array<string, list<string>> by class, the SHA-256 of its file in the official 2.4.0 and 2.5.0 archives, once when both have the same */
	public const DIGESTS = [
		'OCA\\Tables\\Service\\ImportService' => ['34006facb93034fe13c36970869e60b45d56f4edea416bbb4add44459f666cb7'],
		'OCA\\Tables\\Service\\RowService' => ['2b3f3f5abf0fee58545ac1a24422d58f4d127edc8c98d52f0e75d6bf4f1f2786', 'c69848048e5035bd2d0f396f5278720cdd1e1f8870f9f42e5fe07b36f4a99ec3'],
		'OCA\\Tables\\Model\\ImportStats' => ['c235809131d92c48c668069fcd2223af056d84fbeb47543d049ffe9558db9f52'],
		'OCA\\Tables\\Db\\RowCellNumberMapper' => ['343b31acf720a91cdabd8b7afce36d5c33b6481378cd78d0eca6c6ce4a750065'],
		'OCA\\Tables\\Helper\\ColumnsHelper' => ['31acac25e160c3af7f536fb9067a610dd87ac918600646489897f896b77bc507', 'c8aa3187d02b9b2321f99c49914cf024ecbad7eb3cc4a96bbc00b2bb9b8c7b1a'],
		'OCA\\Tables\\Service\\ColumnTypes\\DatetimeBusiness' => ['ab25d9e6f89be46a05213bc01543c4aa400e6c4e970f3a8bff50f80586aadc7e'],
		'OCA\\Tables\\Service\\ColumnTypes\\DatetimeDateBusiness' => ['1695df630d9ddae40f4fd5f5d455b920323d76d3a1e1d768f8212ba27fae573e'],
		'OCA\\Tables\\Service\\ColumnTypes\\DatetimeTimeBusiness' => ['7e12fb375599878de9178c92893868456678b9c75332aa0ec29c6df2fe27177c'],
		'OCA\\Tables\\Service\\ColumnTypes\\IColumnTypeBusiness' => ['4593a4da6825c65257a222c5621091d3d8e570f72b3ed1616e1d456b94563ea1'],
		'OCA\\Tables\\Service\\ColumnTypes\\NumberBusiness' => ['90b41f1cd635e641d4590214a5279ebd12b0d96794407a16e9b870c901fae296'],
		'OCA\\Tables\\Service\\ColumnTypes\\NumberProgressBusiness' => ['1507d79b91e9202066ef6a4120dd741961bed36fc196b31042d2a0bd354d5d61'],
		'OCA\\Tables\\Service\\ColumnTypes\\NumberStarsBusiness' => ['63b34032ea78b33096ea53d79948d731a9eb63753bf0ea95d2340bc22859e7a9'],
		'OCA\\Tables\\Service\\ColumnTypes\\RelationBusiness' => ['c1a4ec52a8505947b3fe79266b66cdab262e15d9e4fc70d25c8393860d165504'],
		'OCA\\Tables\\Service\\ColumnTypes\\SelectionBusiness' => ['4dd882579e6a884896793e5aa8ede21a5f53e6a1f56dc8ed067129bd33b9afac'],
		'OCA\\Tables\\Service\\ColumnTypes\\SelectionCheckBusiness' => ['58edb5307c8b79f5543e5b1ed14e5ea6e3ceec1c7d4baec8f4973794bb6446a3'],
		'OCA\\Tables\\Service\\ColumnTypes\\SelectionMultiBusiness' => ['482d59c39beb4da2c0d183544da98241785424150a9ccadd2f28f22700033bbd'],
		'OCA\\Tables\\Service\\ColumnTypes\\SuperBusiness' => ['c4ef6393e131d63845fb989b00b299820af6d9003eaab35aca3c9fd69f839782'],
		'OCA\\Tables\\Service\\ColumnTypes\\TextLineBusiness' => ['c5d695e26c12e64a65cf7a431aa62103fae4fbfeb24ae9d2b0f2438a53ceab68'],
		'OCA\\Tables\\Service\\ColumnTypes\\TextLinkBusiness' => ['a78790be41c58cd963dd0a0a782b8ac46b6fdd53cb97cb81434ac8459f4510d9'],
		'OCA\\Tables\\Service\\ColumnTypes\\TextLongBusiness' => ['04f89c77946b61a2dd14d4b9221dbfcb1c41ed59cd234341cff10e290cdee382'],
		'OCA\\Tables\\Service\\ColumnTypes\\TextRichBusiness' => ['e955205c4b40467fe025c367fb4f514bdcf26c53d812657177009818b4f39cc2'],
		'OCA\\Tables\\Service\\ColumnTypes\\UsergroupBusiness' => ['8770257483b05612dcf03dc503f40d1d27844977f12235e215516494ec69b409', 'f15ad4de6d5205799c8ca638258e0f1baa2c9b8216ddf6f52621e33535915581'],
	];

	/** Prevents construction of this fixed list. */
	private function __construct() {
	}

	/** @return bool whether the installed files are the ones that were read */
	public static function pinned(): bool {
		foreach (self::DIGESTS as $class => $digests) {
			if (!class_exists($class) && !interface_exists($class)) return false;
			$file = (new \ReflectionClass($class))->getFileName();
			if ($file === false || !is_readable($file) || !in_array(hash_file('sha256', $file), $digests, true)) return false;
		}
		return true;
	}
}
