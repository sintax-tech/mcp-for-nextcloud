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
use OCA\Mcp\Modules\Files\Backups\BackupPlan;
use OCA\Mcp\Modules\Files\Backups\FileBackup;
use OCA\Mcp\Modules\Files\Creation\FileCreation;
use OCA\Mcp\Modules\Files\Creation\ProtectedFileDestination;
use OCA\Mcp\Modules\Files\Creation\UploadBase64Action;
use OCA\Mcp\Modules\Files\Creation\UploadBase64Preview;
use OCA\Mcp\Modules\Files\Editing\ProtectedFileReplacement;
use OCA\Mcp\Modules\Files\Editing\ReplaceBase64Action;
use OCA\Mcp\Modules\Files\Editing\ReplaceBase64Preview;
use OCA\Mcp\Modules\Files\Editing\ReplacementReceipt;
use OCA\Mcp\Modules\Files\Tools\ReplaceBase64;
use OCA\Mcp\Modules\Files\Tools\UploadBase64;
use OCA\Mcp\Modules\Files\Presentation\CreationMessages;
use OCA\Mcp\Modules\Files\Presentation\EditingMessages;
use OCA\Mcp\Modules\Files\Writing\ContentTypeGate;
use OCA\Mcp\Modules\Files\Writing\ContentWritePlan;
use OCA\Mcp\Platform\Backups\BackupCopies;
use OCA\Mcp\Platform\Backups\BackupLocation;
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
	private ReplaceBase64 $replaceTool;

	protected function setUp(): void {
		parent::setUp();
		$wiring = FilesCatalogWiring::of($this->module);
		$access = $wiring->named('accessInfo');
		$locks = $wiring->named('locks');
		$root = $this->visibilityRoot();
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($this->user);
		$visibility = new FilesAccessGuard($this->config->mock($this), $this->tagMapper, $root);
		$location = new BackupLocation(
			\OCA\Mcp\Tests\Unit\Service\BackupDocumentFixture::fromConfig($this, $this->config->appConfig($this)));
		$policy = new BackupCopies($location, $this->apps, $this->users);
		$types = (new FileTypePolicyFixture())->guard($this);
		$creation = new FileCreation($access, new SharedWriteGuard($access), $wiring->named('checkout'), $this->filenames,
			$visibility, $this->creationLogger, $locks, $types, $location, $this->tree->exclusiveCreation($this->config->mock($this)));
		$destination = new ProtectedFileDestination(new ActorRoot($root, $session), $creation, new SharedWriteGuard($access),
			$access, $visibility, $this->createMock(LoggerInterface::class));
		$replacement = new ProtectedFileReplacement(new ActorRoot($root, $session), $visibility,
			new ContentWritePlan(new SharedWriteGuard($access), $access, $locks, new BackupPlan($location, $policy)),
			new SharedWriteGuard($access), new ContentTypeGate($types),
			new FileBackup($this->apps, $this->users, $this->time, $this->config->mock($this), $visibility, $locks, $location, $policy),
			$locks, new ReplacementReceipt($visibility, $access), $this->createMock(LoggerInterface::class));
		$checkout = $wiring->named('checkout');
		$this->tool = new UploadBase64(new UploadBase64Action($destination, $checkout), new UploadBase64Preview($destination, $checkout));
		$this->replaceTool = new ReplaceBase64(new ReplaceBase64Action($replacement, $checkout), new ReplaceBase64Preview($replacement, $checkout));
	}

	/** @return array<string, mixed> the plan of files_replace_base64 */
	private function replacePlan(array $arguments): array {
		return $this->replaceTool->preview($arguments, new ToolContext('alice'));
	}

	/** @return array<string, mixed> the confirmed files_replace_base64 call */
	private function replaceExecute(array $arguments): array {
		return $this->replaceTool->execute($arguments + ['confirm' => true], new ToolContext('alice'));
	}

	/** @return string the current ETag of the test file */
	private function ataEtag(): string {
		return (string)$this->tree->nodes['/alice/files/Documentos/ata.md']['etag'];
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
		$read = $this->tool('files_read', ['path' => '/Documentos/roundtrip.bin', 'as_files' => true]);
		$blob = base64_decode($read['content'][0]['resource']['blob'], true);
		$this->assertSame(hash('sha256', self::BYTES), hash('sha256', $blob));
		$this->assertSame(self::BYTES, $blob);
	}

	public function testReplaceDefinitionIsAnEditWriteToolWithPathContentBase64AndEtag(): void {
		$definition = ReplaceBase64::definition();
		$this->assertSame(['files_replace_base64', 'files', 'edit'], [$definition->name, $definition->module, $definition->operation]);
		$this->assertSame(['path', 'content_base64'], $definition->inputSchema['required']);
		$this->assertSame(['path', 'content_base64', 'etag', 'confirm_shared'], array_keys($definition->inputSchema['properties']));
		$this->assertFalse($definition->inputSchema['additionalProperties']);
	}

	public function testReplacePlanNamesTheFileTheDecodedSizeAndTheLimitWithoutWriting(): void {
		$plan = $this->replacePlan(['path' => '/Documentos/ata.md', 'content_base64' => base64_encode(self::BYTES), 'etag' => $this->ataEtag()]);
		$this->assertSame('files_replace_base64', $plan['action']);
		$this->assertSame('/Documentos/ata.md', $plan['path']);
		$this->assertSame('/Documentos/ata.md', $plan['replaces']['path']);
		$this->assertSame(strlen(self::BYTES), $plan['size']);
		$this->assertSame(hash('sha256', self::BYTES), $plan['sha256']);
		$this->assertSame($this->checkoutLimit(), $plan['maxBytes']);
		$this->assertSame(EditingMessages::planReplaceBase64(), $plan['message']);
		$this->assertSame("# Ata\nol\u00e1", (string)$this->tree->node('/alice/files/Documentos/ata.md')->getContent());
	}

	public function testReplaceWithoutEtagIsRefusedBeforeAnyWrite(): void {
		try {
			$this->replaceExecute(['path' => '/Documentos/ata.md', 'content_base64' => base64_encode(self::BYTES)]);
			$this->fail('missing etag accepted');
		} catch (ToolFailure $e) {
			$this->assertSame(EditingMessages::replaceEtagRequired(), $e->getMessage());
		}
		$this->assertSame("# Ata\nol\u00e1", (string)$this->tree->node('/alice/files/Documentos/ata.md')->getContent());
	}

	public function testReplaceWithAWrongEtagIsRefusedAndNothingIsWritten(): void {
		foreach ([true, false] as $confirmed) {
			try {
				$args = ['path' => '/Documentos/ata.md', 'content_base64' => base64_encode(self::BYTES), 'etag' => 'stale-etag'];
				if ($confirmed) {
					$this->replaceExecute($args);
				} else {
					$this->replacePlan($args);
				}
				$this->fail('stale etag accepted');
			} catch (ToolFailure) {
			}
		}
		$this->assertSame("# Ata\nol\u00e1", (string)$this->tree->node('/alice/files/Documentos/ata.md')->getContent());
	}

	public function testReplaceWithInvalidBase64OrOverTheLimitIsRefusedBeforeAnyWrite(): void {
		$limit = $this->checkoutLimit();
		$cases = [
			['content_base64' => 'not base64 !!!', 'etag' => $this->ataEtag()],
			['content_base64' => base64_encode(str_repeat("\x00", $limit + 1)), 'etag' => $this->ataEtag()],
		];
		foreach ($cases as $case) {
			foreach ([true, false] as $confirmed) {
				$args = ['path' => '/Documentos/ata.md'] + $case;
				try {
					if ($confirmed) {
						$this->replaceExecute($args);
					} else {
						$this->replacePlan($args);
					}
					$this->fail('refused payload accepted');
				} catch (ToolFailure|ArgumentValidationException) {
				}
			}
		}
		$this->assertSame("# Ata\nol\u00e1", (string)$this->tree->node('/alice/files/Documentos/ata.md')->getContent());
	}

	public function testReplaceOfAMissingFileIsNotFound(): void {
		try {
			$this->replacePlan(['path' => '/Documentos/missing.bin', 'content_base64' => base64_encode(self::BYTES)]);
			$this->fail('missing file accepted');
		} catch (ToolFailure $e) {
			$this->assertStringContainsString('not found', strtolower($e->getMessage()));
		}
	}

	public function testConfirmedReplaceWritesInPlaceKeepingTheFileId(): void {
		$node = $this->tree->node('/alice/files/Documentos/ata.md');
		$fileId = (int)$node->getId();
		$result = $this->replaceExecute(['path' => '/Documentos/ata.md', 'content_base64' => base64_encode(self::BYTES), 'etag' => $this->ataEtag()]);
		$receipt = json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		$this->assertSame('/Documentos/ata.md', $receipt['path']);
		$this->assertSame(strlen(self::BYTES), $receipt['size']);
		$this->assertSame('replaced', $receipt['outcome']);
		$this->assertTrue($receipt['verified']);
		$this->assertSame(hash('sha256', self::BYTES), $receipt['sha256']);
		$this->assertSame($this->checkoutLimit(), $receipt['maxBytes']);
		$after = $this->tree->node('/alice/files/Documentos/ata.md');
		$this->assertSame($fileId, (int)$after->getId(), 'the replace keeps the same file id, so the version history stays attached');
		$this->assertSame(self::BYTES, (string)$after->getContent());
		$read = $this->tool('files_read', ['path' => '/Documentos/ata.md', 'as_files' => true]);
		$this->assertSame(self::BYTES, base64_decode($read['content'][0]['resource']['blob'], true));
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
