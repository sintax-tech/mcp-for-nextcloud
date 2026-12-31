<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Tables\Integration;

/**
 * The importer of Tables, the classes that match columns and read each value, and the parts of the spreadsheet library that
 * build the sheet, by the content of their files. The plan says what the importer will do with every cell, and only these
 * sources were read to say it. A release that changes one of them, or mixes files of two, keeps the import closed.
 */
final class ImportSources {
	/** @var array<string, string> by class, the SHA-256 of its file in both releases */
	private const BOTH = [
		'OCA\\Tables\\Service\\ImportService' => '34006facb93034fe13c36970869e60b45d56f4edea416bbb4add44459f666cb7',
		'OCA\\Tables\\Model\\ImportStats' => 'c235809131d92c48c668069fcd2223af056d84fbeb47543d049ffe9558db9f52',
		'OCA\\Tables\\Db\\RowCellNumberMapper' => '343b31acf720a91cdabd8b7afce36d5c33b6481378cd78d0eca6c6ce4a750065',
		'OCA\\Tables\\Service\\ColumnTypes\\DatetimeBusiness' => 'ab25d9e6f89be46a05213bc01543c4aa400e6c4e970f3a8bff50f80586aadc7e',
		'OCA\\Tables\\Service\\ColumnTypes\\DatetimeDateBusiness' => '1695df630d9ddae40f4fd5f5d455b920323d76d3a1e1d768f8212ba27fae573e',
		'OCA\\Tables\\Service\\ColumnTypes\\DatetimeTimeBusiness' => '7e12fb375599878de9178c92893868456678b9c75332aa0ec29c6df2fe27177c',
		'OCA\\Tables\\Service\\ColumnTypes\\IColumnTypeBusiness' => '4593a4da6825c65257a222c5621091d3d8e570f72b3ed1616e1d456b94563ea1',
		'OCA\\Tables\\Service\\ColumnTypes\\NumberBusiness' => '90b41f1cd635e641d4590214a5279ebd12b0d96794407a16e9b870c901fae296',
		'OCA\\Tables\\Service\\ColumnTypes\\NumberProgressBusiness' => '1507d79b91e9202066ef6a4120dd741961bed36fc196b31042d2a0bd354d5d61',
		'OCA\\Tables\\Service\\ColumnTypes\\NumberStarsBusiness' => '63b34032ea78b33096ea53d79948d731a9eb63753bf0ea95d2340bc22859e7a9',
		'OCA\\Tables\\Service\\ColumnTypes\\RelationBusiness' => 'c1a4ec52a8505947b3fe79266b66cdab262e15d9e4fc70d25c8393860d165504',
		'OCA\\Tables\\Service\\ColumnTypes\\SelectionBusiness' => '4dd882579e6a884896793e5aa8ede21a5f53e6a1f56dc8ed067129bd33b9afac',
		'OCA\\Tables\\Service\\ColumnTypes\\SelectionCheckBusiness' => '58edb5307c8b79f5543e5b1ed14e5ea6e3ceec1c7d4baec8f4973794bb6446a3',
		'OCA\\Tables\\Service\\ColumnTypes\\SelectionMultiBusiness' => '482d59c39beb4da2c0d183544da98241785424150a9ccadd2f28f22700033bbd',
		'OCA\\Tables\\Service\\ColumnTypes\\SuperBusiness' => 'c4ef6393e131d63845fb989b00b299820af6d9003eaab35aca3c9fd69f839782',
		'OCA\\Tables\\Service\\ColumnTypes\\TextLineBusiness' => 'c5d695e26c12e64a65cf7a431aa62103fae4fbfeb24ae9d2b0f2438a53ceab68',
		'OCA\\Tables\\Service\\ColumnTypes\\TextLinkBusiness' => 'a78790be41c58cd963dd0a0a782b8ac46b6fdd53cb97cb81434ac8459f4510d9',
		'OCA\\Tables\\Service\\ColumnTypes\\TextLongBusiness' => '04f89c77946b61a2dd14d4b9221dbfcb1c41ed59cd234341cff10e290cdee382',
		'OCA\\Tables\\Service\\ColumnTypes\\TextRichBusiness' => 'e955205c4b40467fe025c367fb4f514bdcf26c53d812657177009818b4f39cc2',
		'OCA\\Tables\\Service\\ColumnService' => 'adf5dce02dbcf10a808e5a09bb92806f6a2b1b66b799c18b7ef562ab5184cb3a',
		'OCA\\Tables\\Db\\ColumnMapper' => 'b9944069d35452c84d0543ff882688f68240a7529066e74b8d243fbda2841e9a',
		'OCA\\Tables\\Event\\RowAddedEvent' => 'e5723c37c00e6af34987d032ec427d0366078b52e6659f6524e640b4d0051828',
		'OCA\\Tables\\Event\\AbstractRowEvent' => 'dcbdc079473d00db505e789fe89795c2b498ebcab762e35eeaa4f4f7282b38e4',
		'OCA\\Tables\\Model\\Public\\Row' => 'a25bbf0c70353207b543ad4529fdd0d6773d3fd41c4cf3beb738f23f771bbec0',
		'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\IOFactory' => '5e9cdea85509a2db54a2c7ef1b48f238d62d6f9110363b1ce8bba00ac01046e5',
		'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Spreadsheet' => '619946b2ac0dee95a671c312182cc9280f0d6027fee10f56fb40c7b3bab608e0',
		'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Reader\\Csv' => '019bb6c31ec714d766d7957bf1398cfaa2a0f5f3a2a65c00360c1ae018c0bcb9',
		'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Reader\\Csv\\Delimiter' => '756ff02e00ab0721eacc522868a43f9140e271f2e5242b7e9d43981c16784970',
		'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Reader\\Xlsx\\Hyperlinks' => 'e2faf0d54576123da8d43697b96dcc29ee4fb4c449178e1b4142dc6706a23255',
		'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Cell\\DataType' => '8b9070f033c7456f838a9fad2f8140c2cec5ece52e9b131382f59d29bacae4fe',
		'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Cell\\DefaultValueBinder' => '89c7c06a96e17b772fadb5647ac723c8b8cb42227cf2c294638a7b27df954b6b',
		'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Shared\\Date' => '348389559dceb8607c904f212e69e17f7ad4428bbb786d019bb5c0f5ad8e8923',
		'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Shared\\StringHelper' => 'ba68e2d2527b2e6c3b3b344b6a9391e74e70f397d5ea096c4eb7e77def358fcb',
		'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Style\\NumberFormat\\DateFormatter' => '1cbeff3f9afb345ec48aedd9cc7d3fa0548eeacba043005e30c01b6a7f38f24c',
		'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Worksheet\\Row' => '8eaf032f3e3446dcc144b33510361fe1a98ca71d4bb4eed4abf8f6fba71ec297',
		'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Worksheet\\RowIterator' => '8afe8af2897b5947f1307c3b031d8c8587d93a8f265508ee647642d30c793fda',
		'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Worksheet\\CellIterator' => '65eb89db00e53d2002c723d3291ce1c5949918c63ae4504f0b9c30ab00a791b9',
		'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Worksheet\\RowCellIterator' => '31dada3b5f942981ebe4bcf9374ceed7c96e8c7130f8003f671252263ea7701c',
	];

	/** @var array<string, array<string, string>> by release, the files that are its own */
	private const OWN = [
		'2.4.0' => [
			'OCA\\Tables\\Service\\RowService' => '2b3f3f5abf0fee58545ac1a24422d58f4d127edc8c98d52f0e75d6bf4f1f2786',
			'OCA\\Tables\\Helper\\ColumnsHelper' => '31acac25e160c3af7f536fb9067a610dd87ac918600646489897f896b77bc507',
			'OCA\\Tables\\Service\\ColumnTypes\\UsergroupBusiness' => '8770257483b05612dcf03dc503f40d1d27844977f12235e215516494ec69b409',
			'OCA\\Tables\\Db\\Row2Mapper' => 'c668a86f92b253abb29c4c0f7a830e2dd8d5dde627449beae2cab3878fc51113',
			'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Reader\\BaseReader' => '3efc9c03c1f5d37444668378ba6a01629cb400dbdbb0b6f865101cf1d49a8de7',
			'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Reader\\Xlsx' => '45cec14ffe99c7d6636d1423d7bfd2b1cd73c94855387e0d90d1fd97f1d7a043',
			'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Reader\\Xlsx\\ColumnAndRowAttributes' => '6fcf23d39a95eadcaeafafe944450c605c5b896d02f848c618156167afdea57a',
			'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Reader\\Security\\XmlScanner' => 'bbd4571961d247b1a88305cebb020dbd31186f99648a9002d80f4a5286d10ba5',
			'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Cell\\Cell' => '45f359eef6c2d56a2a4b18258158474a171bb5010390746aa2b27e648837c46c',
			'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Cell\\Coordinate' => '0fe78500f9570f82ae63cc7cbd56bf8b6ccfee8f31a57bfe45a44e3c68504c00',
			'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Style\\NumberFormat\\Formatter' => 'dd27d48962a4922414dee3e768e81c98abcd9c04bc3235cb130e03b3a40d4b4d',
			'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Style\\NumberFormat\\NumberFormatter' => '970fbc2f3f1f448b278987dc54f0d011e1362b4507ea8e96681b942347fa9b95',
			'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Worksheet\\Worksheet' => '2ea20f9941a0dc2a17e5ff508bec50289ca5d7a911a9470bf0f9c1e5a4927035',
		],
		'2.5.0' => [
			'OCA\\Tables\\Service\\RowService' => 'c69848048e5035bd2d0f396f5278720cdd1e1f8870f9f42e5fe07b36f4a99ec3',
			'OCA\\Tables\\Helper\\ColumnsHelper' => 'c8aa3187d02b9b2321f99c49914cf024ecbad7eb3cc4a96bbc00b2bb9b8c7b1a',
			'OCA\\Tables\\Service\\ColumnTypes\\UsergroupBusiness' => 'f15ad4de6d5205799c8ca638258e0f1baa2c9b8216ddf6f52621e33535915581',
			'OCA\\Tables\\Db\\Row2Mapper' => '154ced4a50159fad04c735df164286dcb084ede2976643ea77f948002021d59f',
			'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Reader\\BaseReader' => '09cc175e5f744c6aa9fdbc57c07fe9b2ada20b7a1801f7cf8e71b15e0ec5a804',
			'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Reader\\Xlsx' => '3224b9b19f5fb352c7ebc7498e8c44c33f3e378ac124c86d18d3a898257cea30',
			'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Reader\\Xlsx\\ColumnAndRowAttributes' => '34f199fea48c74d8f9db25b091fd5b99e4db07f58af3ca524779fbb157b7d999',
			'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Reader\\Security\\XmlScanner' => 'c4064847b9e12fef9eaf2e676ba1d9346c1cb7e5687f1bdbfed8b087ad263add',
			'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Cell\\Cell' => '5f588bcde81a5bd137ff0463e44814226802e63ca19570e9cf3acb0690af3316',
			'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Cell\\Coordinate' => '178e97f7f0818c9962e2e3ae4de2b889aa6a72674d2941d67b5f7941b2b926dc',
			'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Style\\NumberFormat\\Formatter' => 'a8c9ebcb503e8654c27815ac8f3d73dbf5bd8270e6174e64f14521638231eac9',
			'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Style\\NumberFormat\\NumberFormatter' => '1e81265a708653aec15026a0d6f8b9769560ad1649046ddf10e4748fb112d212',
			'OCA\\Tables\\Vendor\\PhpOffice\\PhpSpreadsheet\\Worksheet\\Worksheet' => 'cb5712bb543a864804431236187c1f0315145d7cacb7ebbae04144ec0b67c3e9',
		],
	];

	/** Prevents construction of this fixed list. */
	private function __construct() {
	}

	/** @return list<string> releases whose files were read */
	public static function releases(): array {
		return array_map(strval(...), array_keys(self::OWN));
	}

	/** @param string $version release of Tables @return array<string, string> the SHA-256 of each file by class, none for a release nobody read */
	public static function of(string $version): array {
		return isset(self::OWN[$version]) ? self::BOTH + self::OWN[$version] : [];
	}

	/** @param string $version installed release @return bool whether every installed file is the one of that release */
	public static function pinned(string $version): bool {
		$digests = self::of($version);
		foreach ($digests as $class => $digest) {
			if (!class_exists($class) && !interface_exists($class)) return false;
			$file = (new \ReflectionClass($class))->getFileName();
			if ($file === false || !is_readable($file) || hash_file('sha256', $file) !== $digest) return false;
		}
		return $digests !== [];
	}
}
