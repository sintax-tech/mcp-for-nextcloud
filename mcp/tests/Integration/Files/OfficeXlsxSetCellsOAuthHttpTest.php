<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Integration\Files;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Files\Office\OfficePackages;
use OCA\Mcp\Tests\Integration\OAuth\OAuthAccountTestCase;
use OCA\Mcp\Tests\Integration\Support\NativeActorContext;
use OCA\Mcp\Tests\Integration\Support\OAuthConsentSession;
use OCP\App\IAppManager;
use OCP\Files\IRootFolder;
use OCP\Server;
use ZipArchive;
/**
 * OF-2: over real OAuth, the plan of files_office_xlsx_set_cells changes nothing; the confirmed call keeps an exact
 * backup, creates a native version, reads every cell back, leaves the formula of another cell untouched, and files_read
 * shows the new values.
 */
final class OfficeXlsxSetCellsOAuthHttpTest extends OAuthAccountTestCase {
	/** @return void */
	public function testNativeXlsxBackupVersionReadbackAndFormula(): void {
		Server::get(IAppManager::class)->loadApp('files_versions');
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'files', 'office_edit', true);
			$policy->setGrant($this->uid, 'files', 'edit', true);
			$root = Server::get(IRootFolder::class)->getUserFolder($this->uid);
			$original = $this->workbook();
			$file = $root->newFile('budget.xlsx', $original);
			NativeActorContext::run($this->uid, static fn () => $file->touch(time() - 120));
			$manager = Server::get('OCA\\Files_Versions\\Versions\\IVersionManager');
			$before = count($manager->getVersionsForFile($this->user, $file));
			$args = ['path' => '/budget.xlsx', 'sheet' => 'Plan', 'cells' => ['A1' => 'Total <&> geral', 'B1' => 12.5, 'D2' => true, 'E2' => str_repeat('x', 300)]];
			$plan = $client->tool('files_office_xlsx_set_cells', $args);
			self::assertTrue($plan->ok(), $plan->describe());
			self::assertTrue($plan->structured()['requiresConfirmation']);
			self::assertSame($original, $file->getContent(), 'the plan changes no byte of the workbook');
			// Each value is shown as a bounded preview with its length; a long one is cut.
			self::assertSame(['kind' => 'text', 'value' => 'Nome', 'length' => 4, 'truncated' => false], $plan->structured()['cells'][0]['before']);
			self::assertSame(['kind' => 'text', 'value' => str_repeat('x', 120), 'length' => 300, 'truncated' => true], $plan->structured()['cells'][3]['after']);
			$confirm = $args + ['confirm' => true] + (isset($plan->structured()['plan_state']) ? ['plan_state' => $plan->structured()['plan_state']] : []);
			$done = $client->tool('files_office_xlsx_set_cells', $confirm);
			self::assertTrue($done->ok(), $done->describe());
			$receipt = $done->json();
			self::assertSame('replaced', $receipt['outcome']);
			self::assertTrue($receipt['verified']);
			self::assertTrue($receipt['confirmed'], 'every cell read back from the stored file');
			// The receipt compares each cell read back in full and says whether it matches, without echoing the value.
			self::assertSame(['kind' => 'text', 'length' => 15, 'matches' => true], $receipt['cells'][0]['readBack']);
			self::assertSame(['kind' => 'number', 'length' => 4, 'matches' => true], $receipt['cells'][1]['readBack']);
			self::assertSame(['kind' => 'boolean', 'length' => 4, 'matches' => true], $receipt['cells'][2]['readBack']);
			self::assertSame(['kind' => 'text', 'length' => 300, 'matches' => true], $receipt['cells'][3]['readBack']);
			self::assertStringNotContainsString(str_repeat('x', 121), $done->text(), 'no value is echoed whole');
			self::assertTrue($receipt['backupVerified']);
			self::assertNotEmpty($receipt['backup']);
			self::assertSame($original, $root->get(ltrim($receipt['backup'], '/'))->getContent(), 'the backup holds the original byte for byte');
			$stored = $root->get('budget.xlsx');
			self::assertSame((int)$file->getId(), (int)$stored->getId());
			self::assertGreaterThan($before, count($manager->getVersionsForFile($this->user, $stored)), 'native Files version created by the confirmed edit');
			$package = Server::get(OfficePackages::class)->open($stored->getContent());
			try {
				$sheet = $package->part('xl/worksheets/sheet1.xml');
				self::assertStringContainsString('<c r="C1" s="1"><f>B1*2</f><v>20</v></c>', $sheet, 'the formula of another cell is untouched');
				self::assertStringContainsString('<c r="B1" s="1"><v>12.5</v></c>', $sheet, 'the style of the cell is kept');
				self::assertStringContainsString('fullCalcOnLoad="1"', $package->part('xl/workbook.xml'));
				self::assertSame('<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>Nome</t></si></sst>', $package->part('xl/sharedStrings.xml'));
				self::assertSame('untouched-styles', $package->part('xl/styles.xml'));
			} finally { $package->close(); }
			$read = $client->tool('files_read', ['path' => '/budget.xlsx']);
			self::assertTrue($read->ok(), $read->describe());
			self::assertStringContainsString("Total <&> geral\t12.5\t20", $read->text());
			self::assertStringContainsString('TRUE', $read->text());
		} catch (\Throwable $error) { $failure = $error; throw $error; }
		finally { $session->close($failure); }
	}
	/** @return string real workbook: a shared string, a styled number, a formula depending on it, and an untouched styles part */
	private function workbook(): string {
		$path = tempnam(sys_get_temp_dir(), 'of2-');
		$zip = new ZipArchive();
		self::assertTrue($zip->open($path, ZipArchive::OVERWRITE));
		$rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
		$main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
		try {
			$zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
				. '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
				. '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>'
				. '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
			$zip->addFromString('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="r1" Type="' . $rel . '/officeDocument" Target="xl/workbook.xml"/></Relationships>');
			$zip->addFromString('xl/workbook.xml', '<workbook xmlns="' . $main . '" xmlns:r="' . $rel . '"><sheets><sheet name="Plan" sheetId="1" r:id="s1"/></sheets><calcPr calcId="191029"/></workbook>');
			$zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="s1" Type="' . $rel . '/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="ss" Type="' . $rel . '/sharedStrings" Target="sharedStrings.xml"/><Relationship Id="st" Type="' . $rel . '/styles" Target="styles.xml"/></Relationships>');
			$zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet xmlns="' . $main . '"><dimension ref="A1:C1"/><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" s="1"><v>10</v></c><c r="C1" s="1"><f>B1*2</f><v>20</v></c></row></sheetData></worksheet>');
			$zip->addFromString('xl/sharedStrings.xml', '<sst xmlns="' . $main . '"><si><t>Nome</t></si></sst>');
			$zip->addFromString('xl/styles.xml', 'untouched-styles');
			$zip->close();
			return (string)file_get_contents($path);
		} finally { unlink($path); }
	}
}
