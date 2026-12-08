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
/** OF-1: real OAuth replacement creates its native version and exact backup, and the stored DOCX opens again. */
final class OfficeDocxReplaceOAuthHttpTest extends OAuthAccountTestCase {
	/** @return void */
	public function testNativeDocxBackupVersionAndReadback(): void {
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
			$file = $root->newFile('contract.docx', $original);
			NativeActorContext::run($this->uid, static fn () => $file->touch(time() - 120));
			$manager = Server::get('OCA\\Files_Versions\\Versions\\IVersionManager');
			$before = count($manager->getVersionsForFile($this->user, $file));
			$args = ['path' => '/contract.docx', 'find' => 'Jaworski Ltda', 'replace' => 'New <&> company'];
			$plan = $client->tool('files_office_docx_replace', $args);
			self::assertTrue($plan->ok(), $plan->describe());
			self::assertTrue($plan->structured()['requiresConfirmation']);
			self::assertStringContainsString('Replace a passage of', $plan->text());
			self::assertStringContainsString('Editable DOCX occurrences: 1.', $plan->text());
			self::assertSame($original, $file->getContent(), 'Preview must preserve every source byte');
			$done = $client->tool('files_office_docx_replace', $args + ['confirm' => true, 'plan_state' => $plan->structured()['plan_state']]);
			self::assertTrue($done->ok(), $done->describe());
			$receipt = $done->json();
			self::assertTrue($receipt['docx_verified']);
			self::assertTrue($receipt['backupVerified']);
			self::assertNotEmpty($receipt['backup']);
			self::assertSame($original, $root->get(ltrim($receipt['backup'], '/'))->getContent());
			$stored = $root->get('contract.docx');
			self::assertSame((int)$file->getId(), (int)$stored->getId());
			self::assertGreaterThan($before, count($manager->getVersionsForFile($this->user, $stored)), 'Native Files version created by the confirmed edit');
			$package = Server::get(OfficePackages::class)->open($stored->getContent());
			try {
				$xml = $package->part('word/document.xml');
				self::assertStringContainsString('New &lt;&amp;&gt; company', $xml);
				self::assertStringContainsString('<w:b/>', $xml);
				self::assertStringContainsString('<w:proofErr', $xml);
				self::assertStringContainsString('<a:t>Shape caption</a:t>', $xml);
				self::assertStringContainsString('<w:tabs>', $xml);
				self::assertSame(WordLayoutFixture::footer(), $package->part('word/footer1.xml'));
				self::assertSame('<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"/>', $package->part('word/styles.xml'));
			} finally { $package->close(); }
			$read = $client->tool('files_read', ['path' => '/contract.docx']);
			self::assertTrue($read->ok(), $read->describe());
			self::assertStringContainsString('New <&> company', $read->text());
		} catch (\Throwable $error) { $failure = $error; throw $error; }
		finally { $session->close($failure); }
	}
	/** @return string Real DOCX with a Word proof marker inside split text, plus an untouched stylesheet. */
	private function document(): string {
		$path = tempnam(sys_get_temp_dir(), 'of1-');
		$zip = new ZipArchive();
		self::assertTrue($zip->open($path, ZipArchive::OVERWRITE));
		try {
			$zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/><Override PartName="/word/footer1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/></Types>');
			$zip->addFromString('_rels/.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="r1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
			$zip->addFromString('word/document.xml', WordLayoutFixture::document());
			$zip->addFromString('word/footer1.xml', WordLayoutFixture::footer());
			$zip->addFromString('word/_rels/document.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rFooter" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer" Target="footer1.xml"/></Relationships>');
			$zip->addFromString('word/styles.xml', '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"/>');
			$zip->close();
			return (string)file_get_contents($path);
		} finally { unlink($path); }
	}
}
