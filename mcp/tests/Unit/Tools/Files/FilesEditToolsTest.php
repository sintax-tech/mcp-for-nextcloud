<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Files;

use OCA\Mcp\Modules\Files\Checkout\CheckoutToken;
use OCA\Mcp\Modules\Files\Presentation\EditingMessages;
use OCA\Mcp\Platform\FileAccess\CommonMessages;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;

/**
 * files_replace, files_checkout and the shared-write guard as the Files tools expose them: the read
 * tools gain an access description, every write outside the personal scope asks the user first, and the
 * checkout hands out two single-use links without ever putting the content in the tool result.
 */
final class FilesEditToolsTest extends FilesToolsTestCase {
	private const FILE = '/alice/files/Documentos/ata.md';

	public function testReplaceSwapsTheOnlyOccurrenceAndReturnsTheDiff(): void {
		$out = $this->json('files_replace', ['path' => '/Documentos/ata.md', 'old' => 'Ata', 'new' => 'Ata de']);
		$this->assertSame("# Ata de\nolá", $this->tree->nodes[self::FILE]['content']);
		$this->assertSame(
			"--- antes\n+++ depois\n@@ -1,2 +1,2 @@\n-# Ata\n+# Ata de\n olá\n\\ No newline at end of file\n", $out['diff']);
		$this->assertStringStartsWith('/MCP backups/Documentos/ata.md.', $out['backup']);
		$this->assertSame('personal', $out['access']['scope']);
	}

	/**
	 * A Latin-1 CSV has bytes that mb_scrub cannot decode. Replacing an ASCII snippet must leave every one
	 * of those bytes exactly as it was: writing back the extracted text would have turned each into "?".
	 */
	public function testReplaceLeavesBytesOutsideTheSnippetUntouched(): void {
		$latin1 = "nome;cidade\nJo\xE3o;S\xE3o Paulo\nMaria;Rio\n";
		$this->tree->addFile('/alice/files/Documentos/pessoas.csv', $latin1, 'text/csv');
		$this->json('files_replace', ['path' => '/Documentos/pessoas.csv', 'old' => 'Rio', 'new' => 'Recife']);
		$written = $this->tree->nodes['/alice/files/Documentos/pessoas.csv']['content'];
		$this->assertSame(str_replace('Rio', 'Recife', $latin1), $written);
		$this->assertSame(2, substr_count($written, "\xE3"), 'os acentos Latin-1 precisam sobreviver byte a byte');
		$this->assertStringNotContainsString('?', $written);
	}

	/** A UTF-8 file with a BOM keeps its BOM: mb_scrub and the extractor drop it, the bytes do not. */
	public function testReplaceKeepsTheByteOrderMark(): void {
		$withBom = "\u{FEFF}# Ata\n";
		$this->tree->addFile('/alice/files/Documentos/bom.md', $withBom, 'text/markdown');
		$this->json('files_replace', ['path' => '/Documentos/bom.md', 'old' => 'Ata', 'new' => 'Ata de']);
		$written = $this->tree->nodes['/alice/files/Documentos/bom.md']['content'];
		$this->assertSame("\u{FEFF}# Ata de\n", $written);
		$this->assertStringStartsWith("\u{FEFF}", $written);
	}

	/** Line endings are bytes too: CRLF in, CRLF out, without the extractor normalising them. */
	public function testReplaceKeepsCarriageReturns(): void {
		$this->tree->addFile('/alice/files/Documentos/crlf.txt', "um\r\ndois\r\n", 'text/plain');
		$this->json('files_replace', ['path' => '/Documentos/crlf.txt', 'old' => 'dois', 'new' => 'tres']);
		$this->assertSame("um\r\ntres\r\n", $this->tree->nodes['/alice/files/Documentos/crlf.txt']['content']);
	}

	/** A snippet that is not valid UTF-8 cannot be located safely, so it is refused before anything else. */
	public function testReplaceRefusesASnippetThatIsNotValidUtf8(): void {
		$this->tree->addFile('/alice/files/Documentos/pessoas.csv', "a;\xE3o\n", 'text/csv');
		$this->assertSame(EditingMessages::snippetNotUtf8(),
			$this->failure('files_replace', ['path' => '/Documentos/pessoas.csv', 'old' => "\xE3", 'new' => 'x']));
		$this->assertSame("a;\xE3o\n", $this->tree->nodes['/alice/files/Documentos/pessoas.csv']['content']);
		$this->assertSame([], $this->tree->ops);
	}

	/** The search is over bytes, so the same snippet twice in a Latin-1 file is still ambiguous. */
	public function testReplaceSearchesOccurrencesOverBytes(): void {
		$this->tree->addFile('/alice/files/Documentos/pessoas.csv', "Rio\nS\xE3o\nRio\n", 'text/csv');
		$this->assertSame(EditingMessages::snippetAmbiguous(),
			$this->failure('files_replace', ['path' => '/Documentos/pessoas.csv', 'old' => 'Rio', 'new' => 'x']));
	}

	/**
	 * Restoring a file that lives inside /MCP backups would roll a recovery copy back and then back up that
	 * copy, so the folder would grow on every attempt and the user would be editing their own safety net.
	 */
	public function testVersionRestoreRefusesAFileInsideTheBackupFolder(): void {
		$copy = '/alice/files/MCP backups/Documentos/ata.md.20260921-141320.bak';
		$this->tree->addFile($copy, '# Ata', 'text/markdown');
		$this->assertSame(EditingMessages::backupPath(), $this->failure(
			'files_version_restore',
			['path' => '/MCP backups/Documentos/ata.md.20260921-141320.bak', 'version' => '1759100000', 'confirm' => true],
		));
		$this->assertSame([], $this->tree->ops, 'nem backup do backup, nem escrita, nem remoção');
		$this->assertSame('# Ata', $this->tree->nodes[$copy]['content']);
	}

	/**
	 * /MCP backups is where the copy of an overwritten file waits; a write tool that reached into it could change,
	 * move or expose that copy. Every tool that takes a path refuses it as source and as destination, in the plan
	 * and in the confirmed call, before anything is written. The backup sits inside the user's own folder here, so
	 * the refusal has to come from the rule and not from a file that does not exist.
	 */
	public function testTheBackupFolderIsRefusedForEveryWriteTool(): void {
		$backup = '/MCP backups/Documentos/ata.md.20260921-141320.bak';
		$this->tree->addFile('/alice/files' . $backup, '# Ata', 'text/markdown');
		$calls = [
			'edit' => ['files_edit', ['path' => $backup, 'content' => 'x']],
			'replace' => ['files_replace', ['path' => $backup, 'old' => 'Ata', 'new' => 'x']],
			'checkout' => ['files_checkout', ['path' => $backup]],
			'restore' => ['files_version_restore', ['path' => $backup, 'version' => '1759100000']],
			'mkdir' => ['files_mkdir', ['path' => '/MCP backups/novo']],
			'upload' => ['files_upload', ['path' => '/MCP backups/novo.pdf']],
			'create' => ['files_create', ['path' => '/MCP backups/novo.md', 'content' => 'x']],
			'copy from' => ['files_copy', ['from' => $backup, 'to' => '/Documentos/copia.md']],
			'copy to' => ['files_copy', ['from' => '/Documentos/ata.md', 'to' => '/MCP backups/lixo.md']],
			'move from' => ['files_move', ['from' => $backup, 'to' => '/Documentos/x.md']],
			'move to' => ['files_move', ['from' => '/Documentos/ata.md', 'to' => '/MCP backups/x.md']],
			'move the folder' => ['files_move', ['from' => '/MCP backups', 'to' => '/Arquivo/renomeada']],
		];
		foreach ($calls as $case => [$tool, $arguments]) {
			$this->assertSame(EditingMessages::backupPath(), $this->planFailure($tool, $arguments), "plano de $case");
			$this->assertSame(EditingMessages::backupPath(), $this->failure($tool, $arguments + ['confirm' => true]), "confirmação de $case");
		}
		// A batch lists each blocked item in its plan and runs none of them.
		foreach ([['from' => $backup, 'to' => '/Documentos/x.md'], ['from' => '/Documentos/ata.md', 'to' => '/MCP backups/x.md']] as $move) {
			$plan = $this->plan('files_move_batch', ['moves' => [$move]]);
			$this->assertFalse($plan['ok']);
			$this->assertSame([$move + ['reason' => EditingMessages::backupPath()]], $plan['denied']);
			$this->assertSame(\OCA\Mcp\Modules\Files\Presentation\ReorganizationMessages::batchNotOk(0, 1), $this->failure('files_move_batch', ['moves' => [$move], 'confirm' => true]));
		}
		$mkdirs = ['moves' => [['from' => '/Documentos/ata.md', 'to' => '/Documentos/ata2.md']], 'mkdirs' => ['/MCP backups/x']];
		$plan = $this->plan('files_move_batch', $mkdirs);
		$this->assertFalse($plan['ok']);
		$this->assertSame(EditingMessages::backupPath(), $plan['mkdirs'][0]['reason']);
		$this->assertSame(\OCA\Mcp\Modules\Files\Presentation\ReorganizationMessages::batchNotOk(0, 1), $this->failure('files_move_batch', $mkdirs + ['confirm' => true]));
		$this->assertSame([], $this->tree->ops);
		$this->assertSame('# Ata', $this->tree->nodes['/alice/files' . $backup]['content']);
		$this->assertSame([], $this->batches->rows);
	}

	/** @return string the message of the ToolFailure the plan of a write raised */
	private function planFailure(string $name, array $arguments): string {
		try {
			$this->plan($name, $arguments);
		} catch (ToolFailure $e) {
			return $e->getMessage();
		}
		$this->fail("the plan of $name did not fail");
	}

	/**
	 * The rule is "the MCP never loses a file", and a backup overwrite would lose one. Two edits inside the
	 * same second land on the same base name, so the second has to get its own file and the first has to
	 * still be readable.
	 */
	public function testTwoBackupsInTheSameSecondKeepBothCopies(): void {
		$first = $this->json('files_edit', ['path' => '/Documentos/ata.md', 'content' => 'v2'])['backup'];
		$this->json('files_edit', ['path' => '/Documentos/ata.md', 'content' => 'v3']);
		$second = $this->json('files_edit', ['path' => '/Documentos/ata.md', 'content' => 'v4'])['backup'];
		$this->assertNotSame($first, $second);
		$this->assertStringEndsWith('.bak', $first);
		$this->assertStringEndsWith('-3.bak', $second, 'a terceira cópia precisa de sufixo próprio');
		$this->assertSame("# Ata\nolá", $this->tree->nodes['/alice/files' . $first]['content'], 'a primeira cópia não pode ser sobrescrita');
		$this->assertSame('v3', $this->tree->nodes['/alice/files' . $second]['content'], 'cada guarda o conteúdo que existia na sua hora');
	}

	/**
	 * The upload always takes a backup, so a checkout without files_versions would hand out two links that
	 * cannot work — and the agent would only find out after editing the file locally.
	 */
	public function testCheckoutIsRefusedWhenVersioningIsOff(): void {
		$this->enabled = [];
		$this->assertSame(\OCA\Mcp\Modules\Files\Presentation\VersionMessages::versionsOff(),
			$this->failure('files_checkout', ['path' => '/Documentos/ata.md']));
		$this->assertSame([], $this->store->rows, 'nenhum link pode ser emitido');
		$this->assertSame([], $this->tree->ops);
	}

	/** The plan tells the agent to repeat with the etag, so the checkout has to declare it and compare it with the file. */
	public function testCheckoutAcceptsTheEtagItsPlanAsksFor(): void {
		$etag = $this->plan('files_checkout', ['path' => '/Documentos/ata.md'])['etag'];
		$out = $this->json('files_checkout', ['path' => '/Documentos/ata.md', 'etag' => $etag]);
		$this->assertSame($etag, $out['etag']);
		$this->assertArrayHasKey('download_url', $out);
	}

	/** A different etag aborts the checkout, so no link is minted for a file somebody else changed after the plan. */
	public function testCheckoutWithAStaleEtagMintsNothing(): void {
		$this->assertSame(CommonMessages::conflict(),
			$this->failure('files_checkout', ['path' => '/Documentos/ata.md', 'etag' => 'outro']));
		$this->assertSame([], $this->store->rows, 'nenhum link pode ser emitido');
		$this->assertSame([], $this->issued);
	}

	/** The plan checks the etag too, so a stale one is refused before the user is asked. */
	public function testCheckoutPlanWithAStaleEtagIsRefused(): void {
		$this->expectException(\OCA\Mcp\Mcp\Tools\Results\ToolFailure::class);
		$this->expectExceptionMessage(CommonMessages::conflict());
		$this->plan('files_checkout', ['path' => '/Documentos/ata.md', 'etag' => 'outro']);
	}

	/** NT-1 F1: occurrences that share bytes are still two ("aa" sits at offsets 0 and 1 of "aaa"), so nothing is written. */
	public function testReplaceRefusesAnOverlappingSnippetInThePlanAndTheWrite(): void {
		$this->tree->addFile('/alice/files/Documentos/aaa.txt', 'aaa', 'text/plain');
		$arguments = ['path' => '/Documentos/aaa.txt', 'old' => 'aa', 'new' => 'b'];
		$this->assertSame(EditingMessages::snippetAmbiguous(), $this->failure('files_replace', $arguments));
		$this->assertSame(EditingMessages::snippetAmbiguous(), $this->planFailure('files_replace', $arguments));
		$this->assertSame('aaa', $this->tree->nodes['/alice/files/Documentos/aaa.txt']['content']);
		$this->assertSame([], $this->tree->ops);
	}

	/**
	 * NT-1: the snippet is capped at 64 KiB, in characters by the schema and in bytes by the server, so a multibyte
	 * snippet under the character bound but over the byte one is refused too; one at the limit is replaced.
	 */
	public function testReplaceLimitsTheSnippetTo64KibInCharactersAndBytes(): void {
		$limit = \OCA\Mcp\Platform\Text\UniqueSnippet::MAX_BYTES;
		$content = '<' . str_repeat('a', $limit) . '>' . str_repeat('ç', $limit / 2 + 1);
		$this->tree->addFile('/alice/files/Documentos/grande.txt', $content, 'text/plain');
		try {
			$this->plan('files_replace', ['path' => '/Documentos/grande.txt', 'old' => str_repeat('a', $limit + 1), 'new' => 'X']);
			$this->fail('a snippet over maxLength passed the schema');
		} catch (\InvalidArgumentException) {
			$this->addToAssertionCount(1);
		}
		$multibyte = ['path' => '/Documentos/grande.txt', 'old' => str_repeat('ç', $limit / 2 + 1), 'new' => 'X'];
		$this->assertStringContainsString((string)$limit, $this->planFailure('files_replace', $multibyte));
		$this->assertStringContainsString((string)$limit, $this->failure('files_replace', $multibyte));
		$this->assertSame($content, $this->tree->nodes['/alice/files/Documentos/grande.txt']['content']);
		$this->assertSame([], $this->tree->ops);

		$this->json('files_replace', ['path' => '/Documentos/grande.txt', 'old' => str_repeat('a', $limit), 'new' => 'X']);
		$this->assertSame('<X>' . str_repeat('ç', $limit / 2 + 1), $this->tree->nodes['/alice/files/Documentos/grande.txt']['content']);
	}

	public function testReplaceRefusesASnippetThatIsNotThere(): void {
		$this->assertSame(EditingMessages::snippetMissing(),
			$this->failure('files_replace', ['path' => '/Documentos/ata.md', 'old' => 'inexistente', 'new' => 'x']));
		$this->assertSame([], $this->tree->ops);
	}

	public function testReplaceRefusesAnAmbiguousSnippet(): void {
		$this->tree->addFile('/alice/files/Documentos/repetido.md', 'a a a', 'text/markdown');
		$this->assertSame(EditingMessages::snippetAmbiguous(),
			$this->failure('files_replace', ['path' => '/Documentos/repetido.md', 'old' => 'a', 'new' => 'b']));
		$this->assertSame([], $this->tree->ops);
	}

	public function testReplaceRespectsTheEtagAndWritesNothingOnConflict(): void {
		$this->assertSame(CommonMessages::conflict(),
			$this->failure('files_replace', ['path' => '/Documentos/ata.md', 'old' => 'Ata', 'new' => 'x', 'etag' => 'outro']));
		$this->assertSame("# Ata\nolá", $this->tree->nodes[self::FILE]['content']);
		$this->assertSame([], $this->tree->ops);
	}

	public function testReplaceRefusesBinariesAndTheBackupFolder(): void {
		$this->tree->addFile('/alice/files/foto.jpg', 'bin', 'image/jpeg');
		$this->assertSame(EditingMessages::notText(),
			$this->failure('files_replace', ['path' => '/foto.jpg', 'old' => 'bin', 'new' => 'x']));
		$this->assertSame(EditingMessages::backupPath(),
			$this->failure('files_replace', ['path' => '/MCP backups/ata.md', 'old' => 'Ata', 'new' => 'x']));
	}

	/**
	 * @return array<string, array{string, string}> binary files a client downloads, edits locally and uploads back
	 */
	public static function binaryProvider(): array {
		return [
			'docx' => ['/Documentos/contrato.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
			'xls' => ['/Documentos/planilha.xls', 'application/vnd.ms-excel'],
			'pdf' => ['/Documentos/relatorio.pdf', 'application/pdf'],
			'png' => ['/Documentos/foto.png', 'image/png'],
		];
	}

	/** The checkout never reads the bytes, so any file up to the size limit can be checked out. */
	#[\PHPUnit\Framework\Attributes\DataProvider('binaryProvider')]
	public function testCheckoutIssuesLinksForABinaryFile(string $path, string $mime): void {
		$this->tree->addFile('/alice/files' . $path, "PK\x03\x04\x00\xFF", $mime);
		$out = $this->json('files_checkout', ['path' => $path]);
		$this->assertSame($mime, $out['mime']);
		$this->assertArrayHasKey('download_url', $out);
		$this->assertArrayHasKey('upload_url', $out);
		$this->assertSame($path, $this->store->ofKind(CheckoutToken::KIND_UPLOAD)->path);
	}

	/** files_edit and files_replace keep working on text only: the checkout is the way for binaries. */
	#[\PHPUnit\Framework\Attributes\DataProvider('binaryProvider')]
	public function testEditAndReplaceStillRefuseABinaryFile(string $path, string $mime): void {
		$this->tree->addFile('/alice/files' . $path, "PK\x03\x04\x00\xFF", $mime);
		$this->assertSame(EditingMessages::notText(), $this->failure('files_edit', ['path' => $path, 'content' => 'x']));
		$this->assertSame(EditingMessages::notText(), $this->failure('files_replace', ['path' => $path, 'old' => 'PK', 'new' => 'x']));
		$this->assertSame([], $this->tree->ops);
	}

	/** A binary inside the backup folder is still refused: the folder a user recovers from is never checked out. */
	public function testCheckoutRefusesABinaryInsideTheBackupFolder(): void {
		$this->tree->addFile('/alice/files/MCP backups/contrato.docx.20260921-141320.bak', 'bin', 'application/octet-stream');
		$this->assertSame(EditingMessages::backupPath(),
			$this->failure('files_checkout', ['path' => '/MCP backups/contrato.docx.20260921-141320.bak']));
		$this->assertSame([], $this->store->rows);
	}

	public function testCheckoutReturnsTwoLinksAndNeverTheContent(): void {
		$out = $this->json('files_checkout', ['path' => '/Documentos/ata.md']);
		$this->assertSame(['path', 'etag', 'size', 'mime', 'access', 'download_url', 'upload_url', 'expires_at'], array_keys($out));
		$this->assertArrayNotHasKey('content', $out);
		$this->assertNotSame($out['download_url'], $out['upload_url']);
		$this->assertSame('https://cloud.test/apps/mcp/' . $this->downloadToken(), $out['download_url']);
		$this->assertSame('https://cloud.test/apps/mcp/' . $this->uploadToken(), $out['upload_url']);
		$this->assertSame($this->tree->nodes[self::FILE]['etag'], $out['etag']);
	}

	public function testCheckoutStoresOnlyHashesAndRemembersTheEtag(): void {
		$this->json('files_checkout', ['path' => '/Documentos/ata.md']);
		foreach ($this->store->rows as $row) {
			$this->assertSame(64, strlen((string)$row['token_hash']));
			$this->assertStringNotContainsString('ncmcp_co_', json_encode($row, JSON_THROW_ON_ERROR));
		}
		$upload = $this->store->ofKind(CheckoutToken::KIND_UPLOAD);
		$this->assertSame($this->tree->nodes[self::FILE]['etag'], $upload->etag);
		$this->assertSame('/Documentos/ata.md', $upload->path);
		$this->assertSame((int)$this->tree->nodes[self::FILE]['id'], $upload->fileId);
		$this->assertSame('alice', $upload->userId);
		$this->assertFalse($upload->sharedConfirmed);
	}

	public function testTheTwoLinksHaveTheirOwnLifetimes(): void {
		$out = $this->json('files_checkout', ['path' => '/Documentos/ata.md']);
		$this->assertSame(1790000000 + \OCA\Mcp\Modules\Files\Checkout\CheckoutService::UPLOAD_TTL, $this->store->ofKind(CheckoutToken::KIND_UPLOAD)->expiresAt);
		$this->assertSame(1790000000 + \OCA\Mcp\Modules\Files\Checkout\CheckoutService::DOWNLOAD_TTL, $this->store->ofKind(CheckoutToken::KIND_DOWNLOAD)->expiresAt);
		$this->assertSame(gmdate('Y-m-d\TH:i:s\Z', 1790000000 + \OCA\Mcp\Modules\Files\Checkout\CheckoutService::UPLOAD_TTL), $out['expires_at']);
	}

	/** A checkout of a shared file only issues links once the user confirmed. */
	public function testCheckoutOnASharedFileAsksForConfirmationFirst(): void {
		$this->tree->addFile('/alice/files/Compartilhado/plano.md', 'plano', 'text/markdown', ['scope' => 'shared']);
		$out = $this->json('files_checkout', ['path' => '/Compartilhado/plano.md']);
		$this->assertArrayNotHasKey('download_url', $out);
		$this->assertTrue($out['requiresConfirmation']);
		$this->assertSame('Paulo Exemplo', $out['sharedBy']);
		$this->assertSame([], $this->store->rows);
	}

	public function testCheckoutOnATeamFolderIssuesLinksOnlyAfterConfirmation(): void {
		$this->tree->mountPath = '/alice/files/Engenharia';
		$this->tree->addFile('/alice/files/Engenharia/especificacao.md', 'x', 'text/markdown', ['scope' => 'team']);
		$this->assertTrue($this->json('files_checkout', ['path' => '/Engenharia/especificacao.md'])['requiresConfirmation']);
		$out = $this->json('files_checkout', ['path' => '/Engenharia/especificacao.md', 'confirm_shared' => true]);
		$this->assertArrayHasKey('download_url', $out);
		$this->assertTrue($this->store->ofKind(CheckoutToken::KIND_UPLOAD)->sharedConfirmed);
	}

	public function testEditOnASharedFileAsksForConfirmationWithoutWriting(): void {
		$this->tree->addFile('/alice/files/Compartilhado/plano.md', 'plano', 'text/markdown', ['scope' => 'shared']);
		$out = $this->json('files_edit', ['path' => '/Compartilhado/plano.md', 'content' => 'novo']);
		$this->assertArrayNotHasKey('isError', $this->tool('files_edit', ['path' => '/Compartilhado/plano.md', 'content' => 'novo']));
		$this->assertTrue($out['requiresConfirmation']);
		$this->assertSame('plano', $this->tree->nodes['/alice/files/Compartilhado/plano.md']['content']);
		$this->assertSame([], $this->tree->ops);
	}

	public function testEditWritesOnceTheUserConfirmed(): void {
		$this->tree->addFile('/alice/files/Compartilhado/plano.md', 'plano', 'text/markdown', ['scope' => 'shared']);
		$out = $this->json('files_edit', ['path' => '/Compartilhado/plano.md', 'content' => 'novo', 'confirm_shared' => true]);
		$this->assertSame('novo', $this->tree->nodes['/alice/files/Compartilhado/plano.md']['content']);
		$this->assertSame('-plano', explode("\n", $out['diff'])[3]);
	}

	/** A node Nextcloud refuses to update stays refused, confirmation or not. */
	public function testASharedFileWithoutUpdatePermissionIsDeniedEitherWay(): void {
		$path = '/alice/files/Compartilhado/leitura.md';
		$this->tree->addFile($path, 'x', 'text/markdown',
			['scope' => 'shared', 'permissions' => \OCP\Constants::PERMISSION_READ]);
		foreach ([false, true] as $confirmed) {
			$this->assertSame(CommonMessages::forbidden(),
				$this->failure('files_edit', ['path' => '/Compartilhado/leitura.md', 'content' => 'y', 'confirm_shared' => $confirmed]));
		}
		$this->assertSame([], $this->tree->ops);
	}

	/** The confirmation payload is what the agent shows the user, so it must not be an error. */
	public function testTheConfirmationIsANonErrorResultWithNoDiffAndNoBackup(): void {
		$this->tree->addFile('/alice/files/Compartilhado/plano.md', 'plano', 'text/markdown', ['scope' => 'shared']);
		$result = $this->tool('files_replace', ['path' => '/Compartilhado/plano.md', 'old' => 'plano', 'new' => 'x']);
		$this->assertArrayNotHasKey('isError', $result);
		$payload = json_decode($result['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
		$this->assertSame(['requiresConfirmation', 'scope', 'owner', 'ownerDisplayName', 'sharedBy', 'resource', 'message'],
			array_keys($payload));
		$this->assertSame('/Compartilhado/plano.md', $payload['resource']);
	}

	/** files_read keeps its sole text block pure and puts metadata in structuredContent. */
	public function testReadKeepsItsTextSeparateFromMetadata(): void {
		$result = $this->tool('files_read', ['path' => '/Documentos/ata.md']);
		$this->assertCount(1, $result['content']);
		$this->assertSame("# Ata\nolá", $result['content'][0]['text']);
		$metadata = $result['structuredContent'];
		$this->assertSame(['text', 'path', 'etag', 'size', 'mime', 'access', 'extraction_method', 'lossless', 'truncated', 'returned_characters', 'total_characters'], array_keys($metadata));
		$this->assertSame('personal', $metadata['access']['scope']);
		$this->assertSame($this->tree->nodes[self::FILE]['etag'], $metadata['etag']);
	}

	/** Search results carry the same description a listing does. */
	public function testSearchReportsTheScopeOfEveryHit(): void {
		$this->tree->addFile('/alice/files/Engenharia/ata-equipe.md', 'x', 'text/markdown', ['scope' => 'team']);
		$res = $this->json('files_search', ['query' => 'ata']);
		$entries = $res['files'];
		$scopes = [];
		foreach ($entries as $entry) {
			$scopes[$entry['path']] = $entry['access'];
		}
		$this->assertSame('personal', $scopes['/Documentos/ata.md']['scope']);
		$this->assertSame('team', $scopes['/Engenharia/ata-equipe.md']['scope']);
		$this->assertSame('Engenharia', $scopes['/Engenharia/ata-equipe.md']['teamFolder']);
	}

	/** Downloads and uploads get separate random tokens; two checkouts never repeat one. */
	public function testEveryCheckoutMintsFreshTokens(): void {
		$tokens = [];
		for ($i = 0; $i < 5; $i++) {
			$out = $this->json('files_checkout', ['path' => '/Documentos/ata.md']);
			$tokens[] = $this->uploadToken();
			$tokens[] = $this->downloadToken();
			$this->assertStringStartsWith('ncmcp_co_u_', $this->uploadToken());
			$this->assertStringStartsWith('ncmcp_co_d_', $this->downloadToken());
			$this->assertGreaterThan(40, strlen($this->uploadToken()));
		}
		$this->assertCount(10, array_unique($tokens));
	}

	/** @return iterable<string, array{string, array<string, string>}> files_edit and files_replace over the same file */
	public static function contentWrites(): iterable {
		yield 'edit' => ['files_edit', ['path' => '/Documentos/ata.md', 'content' => 'novo']];
		yield 'replace' => ['files_replace', ['path' => '/Documentos/ata.md', 'old' => 'olá', 'new' => 'novo']];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('contentWrites')]
	public function testFileReplacedDuringWriteIsNotIdentifiedInTheReceipt(string $tool, array $arguments): void {
		$this->tree->afterWrite = function (string $path): void {
			if ($path === self::FILE) {
				$this->tree->nodes[$path]['id'] += 1000;
			}
		};
		$receipt = $this->json($tool, $arguments);
		self::assertArrayHasKey('fileId', $receipt);
		self::assertNull($receipt['fileId']);
	}

	/**
	 * Nextcloud took the read permission away in a hook of the write. The content is written, the file stays visible to
	 * the policy, and the refusal of the re-read ends with where the original is kept instead of leaving the copy unannounced.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('contentWrites')]
	public function testAReadPermissionLostAfterTheWriteStillNamesTheCopy(string $tool, array $arguments): void {
		$this->tree->afterWrite = function (string $path): void {
			if ($path === self::FILE) {
				$this->tree->nodes[$path]['readable'] = false;
			}
		};
		$this->assertMatchesRegularExpression('#^' . preg_quote(CommonMessages::forbidden(), '#') . ' The original is kept in /MCP backups/Documentos/ata\.md\.[0-9-]+\.bak\.$#',
			$this->failure($tool, $arguments));
	}

	/**
	 * An exclusion tag applied while the copy was written hides the file before the write. The answer is the plain
	 * visibility refusal a file hidden from the start gets: the copy mirrors a hidden file, so it is not named.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('contentWrites')]
	public function testAFileExcludedDuringTheCopyGetsOnlyTheVisibilityRefusal(string $tool, array $arguments): void {
		$hidden = false;
		$mapper = $this->createMock(\OCP\SystemTag\ISystemTagObjectMapper::class);
		$mapper->method('getTagIdsForObjects')->willReturnCallback(static function (array $ids) use (&$hidden): array {
			return array_fill_keys($ids, $hidden ? ['999'] : []);
		});
		$this->config->app['mcp'][\OCA\Mcp\Access\Visibility\VisibilityGuard::CONFIG_KEY] = '["999"]';
		$this->visibilityGuard = new \OCA\Mcp\Access\ResourceScope\FilesAccessGuard($this->config->mock($this), $mapper, $this->visibilityRoot());
		$this->setUp();
		$this->tree->afterWrite = static function (string $path) use (&$hidden): void {
			if (str_contains($path, '/MCP backups/')) {
				$hidden = true;
			}
		};
		$this->assertSame(CommonMessages::notFound(), $this->failure($tool, $arguments));
		$this->assertSame("# Ata\nolá", $this->tree->nodes[self::FILE]['content']);
	}

	/**
	 * The file is excluded while it is written and the write then fails. The failure would name the copy of a hidden file,
	 * so the answer is the plain visibility refusal and carries no path.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('contentWrites')]
	public function testAWriteThatFailsOnceTheFileIsHiddenDoesNotNameTheCopy(string $tool, array $arguments): void {
		$hidden = false;
		$mapper = $this->createMock(\OCP\SystemTag\ISystemTagObjectMapper::class);
		$mapper->method('getTagIdsForObjects')->willReturnCallback(static function (array $ids) use (&$hidden): array {
			return array_fill_keys($ids, $hidden ? ['999'] : []);
		});
		$this->config->app['mcp'][\OCA\Mcp\Access\Visibility\VisibilityGuard::CONFIG_KEY] = '["999"]';
		$this->visibilityGuard = new \OCA\Mcp\Access\ResourceScope\FilesAccessGuard($this->config->mock($this), $mapper, $this->visibilityRoot());
		$this->setUp();
		$this->tree->writeFailure = new \RuntimeException('storage failed');
		$this->tree->beforeWrite = static function (string $path) use (&$hidden): void {
			if ($path === self::FILE) {
				$hidden = true;
			}
		};
		$out = $this->failure($tool, $arguments);
		$this->assertSame(CommonMessages::notFound(), $out);
		$this->assertStringNotContainsString('ata.md', $out);
	}

	/** Another client saves while the copy is being taken: files_edit and files_replace refuse and keep the other bytes. */
	#[\PHPUnit\Framework\Attributes\DataProvider('concurrentWrites')]
	public function testChangeAfterTheCopyIsNeverOverwritten(string $tool, array $arguments): void {
		$this->tree->beforeWrite = function (string $path): void {
			if ($path === self::FILE) {
				$this->tree->nodes[self::FILE] = ['content' => 'theirs', 'etag' => 'theirs'] + $this->tree->nodes[self::FILE];
			}
		};
		$out = $this->failure($tool, $arguments);
		$this->assertStringStartsWith(CommonMessages::conflict() . ' ', $out);
		$this->assertStringContainsString('/MCP backups/Documentos/ata.md', $out);
		$this->assertSame('theirs', $this->tree->nodes[self::FILE]['content']);
	}

	/** @return array<string, array{string, array<string, mixed>}> confirmed writes over an existing file */
	public static function concurrentWrites(): array {
		return [
			'files_edit' => ['files_edit', ['path' => '/Documentos/ata.md', 'content' => 'novo', 'confirm' => true]],
			'files_replace' => ['files_replace', ['path' => '/Documentos/ata.md', 'old' => 'olá', 'new' => 'oi', 'confirm' => true]],
		];
	}

	/** Other bytes of the same size with the same ETag, as a second write in one second leaves them, are not the original of the plan. */
	#[\PHPUnit\Framework\Attributes\DataProvider('concurrentWrites')]
	public function testAPlanConfirmsOnlyTheBytesItWasMadeOver(string $tool, array $arguments): void {
		$state = $this->plan($tool, $arguments)['plan_state'];
		$original = $this->tree->nodes[self::FILE]['content'];
		$this->tree->nodes[self::FILE]['content'] = str_replace('Ata', 'ATA', $original);
		$this->assertSame(CommonMessages::conflict(), $this->failure($tool, $arguments + ['plan_state' => $state]));
		$this->assertSame([], $this->tree->ops, 'neither a copy nor a write');
		$this->tree->nodes[self::FILE]['content'] = $original;
		$this->json($tool, $arguments + ['plan_state' => $state]);
		$this->assertNotSame($original, $this->tree->nodes[self::FILE]['content']);
	}

	/** Without the native locking the check under the lock protects nothing: the plan and the write refuse, before any copy. */
	#[\PHPUnit\Framework\Attributes\DataProvider('concurrentWrites')]
	public function testNoNativeLockingIsARefusal(string $tool, array $arguments): void {
		$this->tree->fileLocking = false;
		$this->assertSame(EditingMessages::lockingUnavailable(), $this->planFailure($tool, $arguments));
		$this->assertSame(EditingMessages::lockingUnavailable(), $this->failure($tool, $arguments));
		$this->assertSame([], $this->tree->ops);
	}

	/** A server that writes without asking the check never gets a success; the answer names the copy. */
	#[\PHPUnit\Framework\Attributes\DataProvider('concurrentWrites')]
	public function testAWriteWithoutTheCheckIsNotASuccess(string $tool, array $arguments): void {
		$this->tree->beforeWrite = function (string $path): void {
			$this->tree->writeSignal = $path !== self::FILE;
		};
		$out = $this->failure($tool, $arguments);
		$this->assertStringContainsString('could not be confirmed', $out);
		$this->assertStringContainsString('/MCP backups/Documentos/ata.md', $out);
	}

	/** A write with the same size and ETag between the read and the copy: the copy holds that write and is not announced as the original. */
	#[\PHPUnit\Framework\Attributes\DataProvider('concurrentWrites')]
	public function testACopyOfAnotherWriteIsNotAnnouncedAsTheOriginal(string $tool, array $arguments): void {
		$this->tree->afterOpen = $this->tree->afterContentRead = function (string $path): void {
			if ($path === self::FILE) {
				$this->tree->nodes[self::FILE]['content'] = "# Ata\nolee";
			}
		};
		$out = $this->failure($tool, $arguments);
		$this->assertStringStartsWith(CommonMessages::conflict() . ' The copy in /MCP backups/Documentos/ata.md.', $out);
		$this->assertStringContainsString('may not match the original', $out);
		$this->assertSame("# Ata\nolee", $this->tree->nodes[self::FILE]['content']);
	}

	/** A copy that no longer holds the original when the write starts stops the write. */
	#[\PHPUnit\Framework\Attributes\DataProvider('concurrentWrites')]
	public function testAnInvalidCopyStopsTheWrite(string $tool, array $arguments): void {
		$this->tree->afterWrite = function (string $path): void {
			$this->tree->nodes[$path]['content'] = strrev($this->tree->nodes[$path]['content']);
		};
		$this->assertSame(\OCA\Mcp\Modules\Files\Presentation\FilesMessages::backupFailed(), $this->failure($tool, $arguments));
		$this->assertSame("# Ata\nolá", $this->tree->nodes[self::FILE]['content']);
	}

	/** An original over the read limit is refused before it is read, naming the tool that edits it. */
	#[\PHPUnit\Framework\Attributes\DataProvider('concurrentWrites')]
	public function testAnOriginalOverTheReadLimitIsRefused(string $tool, array $arguments): void {
		$limit = (new \OCA\Mcp\Modules\Files\Extraction\FileReadLimit($this->config->mock($this)))->maxBytes();
		$this->tree->nodes[self::FILE]['size'] = $limit + 1;
		$this->assertSame(EditingMessages::originalTooLarge($limit), $this->planFailure($tool, $arguments));
		$this->assertSame(EditingMessages::originalTooLarge($limit), $this->failure($tool, $arguments));
		$this->assertStringContainsString('files_checkout', EditingMessages::originalTooLarge($limit));
		$this->assertSame([[], [], []], [$this->tree->opened, $this->tree->contentReads, $this->tree->ops]);
	}

	/** The original is read once by the plan; the write reads it to build the change, to copy it and under the lock. */
	#[\PHPUnit\Framework\Attributes\DataProvider('concurrentWrites')]
	public function testTheOriginalIsNeverReadMoreThanNeeded(string $tool, array $arguments): void {
		$reads = fn (): int => count(array_keys($this->tree->opened, self::FILE, true)) + count(array_keys($this->tree->contentReads, self::FILE, true));
		$this->plan($tool, $arguments);
		$this->assertSame(1, $reads());
		$this->json($tool, $arguments);
		$this->assertSame(1 + 3, $reads());
	}

	/** The content is written, but Nextcloud cannot describe the file for the receipt: the refusal still names the copy. */
	public function testReceiptMetadataThatCannotBeReadStillNamesTheCopy(): void {
		$access = $this->createMock(\OCA\Mcp\Platform\FileAccess\NodeAccessInfo::class);
		$access->method('describe')->willThrowException(new \OCP\Files\NotFoundException('gone'));
		$commit = new \OCA\Mcp\Modules\Files\Writing\ContentCommit(AbsentFileTypePolicy::gate($this), $access, $this->tree->unchangedWrite());
		$backup = new \OCA\Mcp\Modules\Files\Backups\FileBackup($this->apps, $this->users, $this->time, $this->config->mock($this));
		try {
			$file = $this->tree->node(self::FILE);
			$commit->commit($backup, $this->tree->rootFolder(), 'alice', $file, '/Documentos/ata.md', 'novo', null, "# Ata\nolá",
				\OCA\Mcp\Modules\Files\Writing\ExpectedFile::holding($file, "# Ata\nolá"));
			$this->fail('A write without its receipt metadata reported success');
		} catch (ToolFailure $e) {
			$this->assertMatchesRegularExpression('#^' . preg_quote(CommonMessages::notFound(), '#') . ' The original is kept in /MCP backups/Documentos/ata\.md\.[0-9-]+\.bak\.$#', $e->getMessage());
		}
		$this->assertSame('novo', $this->tree->nodes[self::FILE]['content'], 'the write itself went through');
	}
}
