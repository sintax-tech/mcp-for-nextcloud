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
/** OF-3: real OAuth replacement creates its native version and exact backup, and the stored PPTX opens again. */
final class OfficePptxReplaceOAuthHttpTest extends OAuthAccountTestCase {
	/** @return void */
	public function testNativePptxBackupVersionAndReadback(): void {
		Server::get(IAppManager::class)->loadApp('files_versions');
		$session = new OAuthConsentSession($this->user, self::VERIFIER, self::CHALLENGE);
		$failure = null;
		try {
			$client = $session->mcp($session->authorize());
			$policy = Server::get(GrantPolicy::class);
			$policy->setGrant($this->uid, 'files', 'office_edit', true);
			$policy->setGrant($this->uid, 'files', 'edit', true);
			$root = Server::get(IRootFolder::class)->getUserFolder($this->uid);
			$original = $this->document();
			$file = $root->newFile('contract.pptx', $original);
			NativeActorContext::run($this->uid, static fn () => $file->touch(time() - 120));
			$manager = Server::get('OCA\\Files_Versions\\Versions\\IVersionManager');
			$before = count($manager->getVersionsForFile($this->user, $file));
			$args = ['path' => '/contract.pptx', 'find' => 'Jaworski Ltda', 'replace' => 'New <&> company'];
			$plan = $client->tool('files_office_pptx_replace', $args);
			self::assertTrue($plan->ok(), $plan->describe());
			self::assertTrue($plan->structured()['requiresConfirmation']);
			self::assertSame($original, $file->getContent(), 'Preview must preserve every source byte');
			$done = $client->tool('files_office_pptx_replace', $args + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']]);
			self::assertTrue($done->ok(), $done->describe());
			$receipt = $done->json();
			self::assertTrue($receipt['contentVerified']);
			self::assertTrue($receipt['backupVerified']);
			self::assertNotEmpty($receipt['backup']);
			self::assertSame($original, $root->get(ltrim($receipt['backup'], '/'))->getContent());
			$stored = $root->get('contract.pptx');
			self::assertSame((int)$file->getId(), (int)$stored->getId());
			self::assertGreaterThan($before, count($manager->getVersionsForFile($this->user, $stored)), 'Native Files version created by the confirmed edit');
			$package = Server::get(OfficePackages::class)->open($stored->getContent());
			try {
				$xml = $package->part('ppt/slides/slide1.xml');
				self::assertStringContainsString('New &lt;&amp;&gt; company', $xml);
				self::assertStringContainsString('b="1"', $xml);
				self::assertSame('untouched-theme', $package->part('ppt/theme/theme1.xml'));
			} finally { $package->close(); }
			$read = $client->tool('files_read', ['path' => '/contract.pptx']);
			self::assertTrue($read->ok(), $read->describe());
			self::assertStringContainsString('New <&> company', $read->text());
		} catch (\Throwable $error) { $failure = $error; throw $error; }
		finally { $session->close($failure); }
	}
	/** @return string real presentation with split runs and an untouched theme part */
	private function document(): string {
		$path = tempnam(sys_get_temp_dir(), 'of3-');
		$zip = new ZipArchive();
		self::assertTrue($zip->open($path, ZipArchive::OVERWRITE));
		$rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
		$p = 'http://schemas.openxmlformats.org/presentationml/2006/main';
		$a = 'http://schemas.openxmlformats.org/drawingml/2006/main';
		try {
			$zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/><Override PartName="/ppt/presentation.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml"/><Override PartName="/ppt/slides/slide1.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slide+xml"/></Types>');
			$zip->addFromString('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="r1" Type="' . $rel . '/officeDocument" Target="ppt/presentation.xml"/></Relationships>');
			$zip->addFromString('ppt/presentation.xml', '<p:presentation xmlns:p="' . $p . '" xmlns:r="' . $rel . '"><p:sldIdLst><p:sldId id="256" r:id="s1"/></p:sldIdLst></p:presentation>');
			$zip->addFromString('ppt/_rels/presentation.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="s1" Type="' . $rel . '/slide" Target="slides/slide1.xml"/></Relationships>');
			$zip->addFromString('ppt/slides/slide1.xml', '<p:sld xmlns:p="' . $p . '" xmlns:a="' . $a . '"><p:cSld><p:spTree><p:sp><p:nvSpPr><p:cNvPr id="1" name="Title"/></p:nvSpPr><p:txBody><a:p><a:r><a:rPr b="1"/><a:t>Jaworski</a:t></a:r><a:r><a:t> Ltda</a:t></a:r></a:p></p:txBody></p:sp></p:spTree></p:cSld></p:sld>');
			$zip->addFromString('ppt/theme/theme1.xml', 'untouched-theme');
			$zip->close();
			return (string)file_get_contents($path);
		} finally { unlink($path); }
	}
}
