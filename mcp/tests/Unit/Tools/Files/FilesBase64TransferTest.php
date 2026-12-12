<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Files;

use OCA\Mcp\Access\ResourceScope\FilesAccessGuard;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\ToolContext;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Files\Creation\FileCreation;
use OCA\Mcp\Modules\Files\Creation\ProtectedFileDestination;
use OCA\Mcp\Modules\Files\Creation\UploadBase64Action;
use OCA\Mcp\Modules\Files\Creation\UploadBase64Preview;
use OCA\Mcp\Modules\Files\Tools\UploadBase64;
use OCA\Mcp\Modules\Files\Presentation\CreationMessages;
use OCA\Mcp\Platform\FileAccess\ActorRoot;
use OCA\Mcp\Platform\FileAccess\SharedWriteGuard;
use OCA\Mcp\Tests\Unit\Access\FileTypes\FileTypePolicyFixture;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Issue #85: generic binary transfer over standard MCP. files_read with as_files returns the original bytes as one
 * embedded resource content block, and files_upload_base64 creates a new file from a strict-base64 argument, both
 * under the checkout limit for the decoded size. Invalid base64 and an oversized payload are refused before any
 * write, and an existing name is refused, never overwritten.
 */
final class FilesBase64TransferTest extends FilesToolsTestCase {
	/** Binary payload with bytes that are not valid UTF-8, the case a text channel corrupts. */
	private const BYTES = "\x89PNG\r\n\x1a\n\x00\xff\xfe binary \x00 payload";
	private UploadBase64 $tool;

	protected function setUp(): void {
		parent::setUp();
		$wiring = FilesCatalogWiring::of($this->module);
		$access = $wiring->named('accessInfo');
		$locks = $wiring->named('locks');
		$root = $this->visibilityRoot();
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($this->user);
		$visibility = new FilesAccessGuard($this->config->mock($this), $this->tagMapper, $root);
		$location = new \OCA\Mcp\Platform\Backups\BackupLocation(
			\OCA\Mcp\Tests\Unit\Service\BackupDocumentFixture::fromConfig($this, $this->config->appConfig($this)));
		$creation = new FileCreation($access, new SharedWriteGuard($access), $wiring->named('checkout'), $this->filenames,
			$visibility, $this->creationLogger, $locks, (new FileTypePolicyFixture())->guard($this),
			$location, $this->tree->exclusiveCreation($this->config->mock($this)));
		$destination = new ProtectedFileDestination(new ActorRoot($root, $session), $creation, new SharedWriteGuard($access),
			$access, $visibility, $this->createMock(LoggerInterface::class));
		$checkout = $wiring->named('checkout');
		$this->tool = new UploadBase64(new UploadBase64Action($destination, $checkout), new UploadBase64Preview($destination, $checkout));
	}

	/** @return array<string, mixed> the plan of files_upload_base64 */
	private function uploadPlan(array $arguments): array {
		return $this->tool->preview($arguments, new ToolContext('alice'));
	}

	/** @return array<string, mixed> the confirmed write */
	private function uploadExecute(array $arguments): array {
		return $this->tool->execute($arguments + ['confirm' => true], new ToolContext('alice'));
	}

	public function testDefinitionIsACreateWriteToolWithPathAndContentBase64(): void {
		$definition = UploadBase64::definition();
		$this->assertSame(['files_upload_base64', 'files', 'create'], [$definition->name, $definition->module, $definition->operation]);
		$this->assertSame(['path', 'content_base64'], $definition->inputSchema['required']);
		$this->assertSame(['path', 'content_base64', 'confirm_shared'], array_keys($definition->inputSchema['properties']));
		$this->assertFalse($definition->inputSchema['additionalProperties']);
	}

	public function testPlanNamesTheFileTheDecodedSizeAndTheLimitWithoutWriting(): void {
		$plan = $this->uploadPlan(['path' => '/Documentos/foto.png', 'content_base64' => base64_encode(self::BYTES)]);
		$this->assertSame('files_upload_base64', $plan['action']);
		$this->assertSame('/Documentos/foto.png', $plan['path']);
		$this->assertSame('foto.png', $plan['name']);
		$this->assertSame('/Documentos', $plan['folder']);
		$this->assertSame(strlen(self::BYTES), $plan['size']);
		$this->assertSame(hash('sha256', self::BYTES), $plan['sha256']);
		$this->assertSame($this->checkoutLimit(), $plan['maxBytes']);
		$this->assertFalse($plan['requiresSharedConfirmation']);
		$this->assertSame(CreationMessages::planUploadBase64(), $plan['message']);
		$this->assertTrue($this->missing('/alice/files/Documentos/foto.png'));
	}

	public function testInvalidBase64IsRefusedInThePlanBeforeAnyWrite(): void {
		try {
			$this->uploadPlan(['path' => '/Documentos/x.bin', 'content_base64' => 'not base64 !!!']);
			$this->fail('invalid base64 accepted in the plan');
		} catch (ArgumentValidationException $e) {
			$this->assertSame(['field' => 'content_base64', 'rule' => CreationMessages::base64Invalid()], $e->details());
		}
		$this->assertTrue($this->missing('/alice/files/Documentos/x.bin'));
	}

	public function testInvalidBase64IsRefusedOnTheConfirmedCallBeforeAnyWrite(): void {
		try {
			$this->uploadExecute(['path' => '/Documentos/x.bin', 'content_base64' => "###"]);
			$this->fail('invalid base64 accepted on confirm');
		} catch (ArgumentValidationException $e) {
			$this->assertSame(['field' => 'content_base64', 'rule' => CreationMessages::base64Invalid()], $e->details());
		}
		$this->assertTrue($this->missing('/alice/files/Documentos/x.bin'));
	}

	public function testAnOversizedPayloadIsRefusedBeforeAnyWrite(): void {
		$limit = $this->checkoutLimit();
		$payload = base64_encode(str_repeat("\x00", $limit + 1));
		foreach ([true, false] as $confirmed) {
			try {
				if ($confirmed) {
					$this->uploadExecute(['path' => '/Documentos/big.bin', 'content_base64' => $payload]);
				} else {
					$this->uploadPlan(['path' => '/Documentos/big.bin', 'content_base64' => $payload]);
				}
				$this->fail('oversized payload accepted');
			} catch (ToolFailure $e) {
				$this->assertSame(CreationMessages::base64TooLarge($limit), $e->getMessage());
			}
		}
		$this->assertTrue($this->missing('/alice/files/Documentos/big.bin'));
	}

	public function testAnExistingNameIsRefusedAndNothingIsOverwritten(): void {
		$existing = $this->tree->node('/alice/files/Documentos/ata.md');
		$before = (string)$existing->getContent();
		foreach ([true, false] as $confirmed) {
			try {
				if ($confirmed) {
					$this->uploadExecute(['path' => '/Documentos/ata.md', 'content_base64' => base64_encode('overwritten')]);
				} else {
					$this->uploadPlan(['path' => '/Documentos/ata.md', 'content_base64' => base64_encode('overwritten')]);
				}
				$this->fail('existing name accepted');
			} catch (ToolFailure|ArgumentValidationException $e) {
				$this->assertStringContainsString('already exists', $e->getMessage());
			}
		}
		$this->assertSame($before, (string)$existing->getContent());
	}

	public function testConfirmedCallWritesTheFileAndTheReceiptVerifiesIt(): void {
		$result = $this->uploadExecute(['path' => '/Documentos/foto.png', 'content_base64' => base64_encode(self::BYTES)]);
		$receipt = json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		$this->assertSame('/Documentos/foto.png', $receipt['path']);
		$this->assertSame(strlen(self::BYTES), $receipt['size']);
		$this->assertSame('saved', $receipt['outcome']);
		$this->assertTrue($receipt['verified']);
		$this->assertSame(hash('sha256', self::BYTES), $receipt['sha256']);
		$this->assertSame($this->checkoutLimit(), $receipt['maxBytes']);
		$this->assertNotNull($receipt['fileId']);
		$this->assertSame(self::BYTES, (string)$this->tree->node('/alice/files/Documentos/foto.png')->getContent());
	}

	public function testReadAsFilesReturnsTheOriginalBytesAsAnEmbeddedResource(): void {
		$this->tree->addFile('/alice/files/Documentos/foto.png', self::BYTES, 'image/png');
		$result = $this->tool('files_read', ['path' => '/Documentos/foto.png', 'as_files' => true]);
		$this->assertSame('resource', $result['content'][0]['type']);
		$resource = $result['content'][0]['resource'];
		$this->assertSame('nc://files/Documentos/foto.png', $resource['uri']);
		$this->assertSame('image/png', $resource['mimeType']);
		$this->assertSame(base64_encode(self::BYTES), $resource['blob']);
		$this->assertSame(self::BYTES, base64_decode($resource['blob'], true));
		$structured = $result['structuredContent'];
		$this->assertSame('/Documentos/foto.png', $structured['path']);
		$this->assertSame(strlen(self::BYTES), $structured['size']);
		$this->assertSame('image/png', $structured['mime']);
		$this->assertSame('base64', $structured['encoding']);
		$this->assertSame($this->checkoutLimit(), $structured['maxBytes']);
	}

	public function testReadAsFilesRefusesAFileOverTheCheckoutLimit(): void {
		$limit = $this->checkoutLimit();
		$this->tree->addFile('/alice/files/Documentos/big.bin', str_repeat("\x00", 8), 'application/octet-stream', ['size' => $limit + 1]);
		try {
			$this->tool('files_read', ['path' => '/Documentos/big.bin', 'as_files' => true]);
			$this->fail('oversized binary read accepted');
		} catch (ToolFailure $e) {
			$this->assertStringContainsString((string)$limit, $e->getMessage());
		}
	}

	public function testRoundTripUploadThenReadAsFilesMatchesTheHash(): void {
		$this->uploadExecute(['path' => '/Documentos/roundtrip.bin', 'content_base64' => base64_encode(self::BYTES)]);
		$hash = $this->json('files_hash', ['path' => '/Documentos/roundtrip.bin', 'algorithms' => ['sha256']]);
		$read = $this->tool('files_read', ['path' => '/Documentos/roundtrip.bin', 'as_files' => true]);
		$blob = base64_decode($read['content'][0]['resource']['blob'], true);
		$this->assertSame($hash['hashes']['sha256']['value'], hash('sha256', $blob));
		$this->assertSame(self::BYTES, $blob);
	}

	/** @return int the effective binary-transfer limit of this test wiring */
	private function checkoutLimit(): int {
		return FilesCatalogWiring::of($this->module)->named('checkout')->maxBytes();
	}

	/** @return bool whether no node exists at the path */
	private function missing(string $path): bool {
		try {
			$this->tree->node($path);
			return false;
		} catch (\OCP\Files\NotFoundException) {
			return true;
		}
	}
}
