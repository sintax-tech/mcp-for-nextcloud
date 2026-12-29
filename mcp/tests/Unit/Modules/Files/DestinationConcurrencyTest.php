<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Modules\Files\Backups\FileBackupCopy;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Platform\FileAccess\DestinationWrite;
use OCA\Mcp\Tests\Unit\Tools\Files\FilesToolsTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** Runs the affected Files tools to their native destination signal after a peer has occupied the name. */
final class DestinationConcurrencyTest extends FilesToolsTestCase {
	/** @return iterable<string, array{string, string, string}> */
	public static function transfers(): iterable {
		yield 'copy file' => ['files_copy', '/Documentos/ata.md', '/peer.txt'];
		yield 'copy folder' => ['files_copy', '/Documentos', '/peer'];
		yield 'move' => ['files_move', '/Documentos/ata.md', '/peer.txt'];
	}

	/** A completed native writer keeps both the destination ID and its bytes. */
	#[DataProvider('transfers')]
	public function testNativeTransferRefusesLateCollision(string $tool, string $from, string $to): void {
		$peerId = $this->occupy('/alice/files' . $to);
		self::assertStringContainsString('already exists', $this->failure($tool, ['from' => $from, 'to' => $to, 'confirm' => true]));
		self::assertSame($peerId->id, $this->tree->nodes['/alice/files' . $to]['id']);
		self::assertSame('peer bytes', $this->tree->nodes['/alice/files' . $to]['content']);
		self::assertArrayHasKey('/alice/files' . $from, $this->tree->nodes);
	}

	/** A native result without the expected destination signal cannot be treated as a success. */
	public function testUnobservedDestinationSignalIsNotSuccess(): void {
		$parent = $this->tree->rootFolder();
		$this->expectException(ToolFailure::class);
		$this->expectExceptionMessage('The server could not confirm that the destination was free.');
		DestinationWrite::run($parent, 'target.txt', null, static fn (): bool => true);
	}

	/** Unsupported storage and hookless partial paths are refused before the native sink. */
	public function testUnsupportedDestinationsNeverReachNativeWrite(): void {
		$parent = $this->tree->rootFolder();
		foreach ([[false, 'target.txt'], [true, 'target.part']] as [$supportsLocking, $name]) {
			$this->tree->supportsLocking = $supportsLocking;
			try {
				DestinationWrite::run($parent, $name, null, static fn () => self::fail('Unsafe native write'));
				self::fail('Unsafe request accepted');
			} catch (ToolFailure) {
				self::assertSame([], $this->tree->ops);
			}
		}
	}


	/** Batch action and undo both report a late collision and leave the source available. */
	public function testBatchAndUndoReportLateDestination(): void {
		$args = ['moves' => [['from' => '/Documentos/ata.md', 'to' => '/peer.txt']], 'confirm' => true];
		$this->occupy('/alice/files/peer.txt');
		$failed = $this->json('files_move_batch', $args);
		self::assertSame([], $failed['moved']);
		self::assertStringContainsString('already exists', $failed['failed']['reason']);
		self::assertSame(['refused', false], [$failed['outcome'], $failed['failed']['uncertain']]);
		self::assertSame('peer bytes', $this->tree->nodes['/alice/files/peer.txt']['content']);
		unset($this->tree->nodes['/alice/files/peer.txt']);
		$this->tree->beforeDestination = null;
		$moved = $this->json('files_move_batch', $args);
		$this->occupy('/alice/files/Documentos/ata.md');
		$undo = $this->json('files_undo_batch', ['batch_id' => $moved['batch_id'], 'confirm' => true]);
		self::assertSame(0, $undo['undone']);
		self::assertStringContainsString('already exists', $undo['conflicts'][0]['reason']);
		self::assertSame('peer bytes', $this->tree->nodes['/alice/files/Documentos/ata.md']['content']);
		self::assertArrayHasKey('/alice/files/peer.txt', $this->tree->nodes);
	}

	/** A peer-created folder is never recorded as a folder the batch could delete on undo. */
	public function testLateBatchFolderIsNeverRecordedAsCreated(): void {
		$target = '/alice/files/Peer';
		$peerId = null;
		$this->tree->beforeDestination = function (string $path) use ($target, &$peerId): void {
			if ($path === $target) {
				$peerId = $this->tree->addFolder($target);
			}
		};
		self::assertStringContainsString('already exists', $this->failure('files_move_batch', [
			'mkdirs' => ['/Peer'],
			'moves' => [['from' => '/Documentos/ata.md', 'to' => '/Peer/ata.md']],
			'confirm' => true,
		]));
		self::assertNotNull($peerId);
		self::assertSame($peerId, $this->tree->nodes[$target]['id']);
		self::assertSame([], $this->batches->rows);
		self::assertArrayHasKey('/alice/files/Documentos/ata.md', $this->tree->nodes);
	}


	/** The refusal reports only folders created in this call before the failure. */
	public function testBatchReportsFolderCreatedBeforeTheSecondFolderFailed(): void {
		$this->occupy('/alice/files/Second');
		$failure = $this->failure('files_move_batch', [
			'mkdirs' => ['/First', '/Second'],
			'moves' => [['from' => '/Documentos/ata.md', 'to' => '/Second/ata.md']],
			'confirm' => true,
		]);
		self::assertStringContainsString('Folders created before the operation stopped: /First.', $failure);
		self::assertStringNotContainsString('/Second', $failure);
		self::assertSame('peer bytes', $this->tree->nodes['/alice/files/Second']['content']);
		self::assertArrayHasKey('/alice/files/First', $this->tree->nodes);
		self::assertSame([], $this->batches->rows);
	}

	/** Plans refuse a destination the View treats as an incomplete upload. */
	public function testCopyAndMovePlansRejectPartialUploadPaths(): void {
		foreach (['files_copy', 'files_move'] as $tool) {
			try {
				$this->plan($tool, ['from' => '/Documentos/ata.md', 'to' => '/pending.part']);
				self::fail('A partial upload destination was planned');
			} catch (ToolFailure $e) {
				self::assertStringContainsString('reserves .part paths for incomplete uploads', $e->getMessage());
			}
		}
		self::assertSame([], $this->tree->ops);
	}

	/** A late collision with a backup name refuses before writing or applying its tags. */
	public function testBackupRefusesLateDestination(): void {
		$target = null;
		$this->tree->beforeDestination = function (string $path) use (&$target): void {
			if (str_ends_with($path, '.bak')) {
				$target = $path;
				$this->tree->addFile($path, 'peer bytes');
			}
		};
		$root = $this->tree->rootFolder();
		$copy = new FileBackupCopy(null, null, null);
		try {
			$copy->copy($root, $root->get('Documentos/ata.md'), '/Documentos/ata.md', '20261228-150000', false, 'alice');
			self::fail('Backup adopted a peer file');
		} catch (ToolFailure $e) {
			self::assertNotNull($target);
			self::assertSame('peer bytes', $this->tree->nodes[$target]['content']);
			self::assertStringContainsString('backup', $e->getMessage());
		}
	}

	/** A peer that fills the newly identified backup before the byte write keeps its bytes. */
	public function testBackupRefusesAFileFilledAfterItsEmptyCreation(): void {
		$target = '/alice/files/MCP backups/Documentos/ata.md.20261228-150000.bak';
		$this->tree->beforeWrite = function (string $path) use ($target): void {
			if ($path === $target) {
				$this->tree->nodes[$target]['content'] = 'peer bytes';
			}
		};
		$root = $this->tree->rootFolder();
		try {
			(new FileBackupCopy(null, null, null))->copy(
				$root, $root->get('Documentos/ata.md'), '/Documentos/ata.md', '20261228-150000', false, 'alice',
			);
			self::fail('Backup overwrote a peer write');
		} catch (ToolFailure) {
			self::assertSame('peer bytes', $this->tree->nodes[$target]['content']);
		}
	}


	/** @return object{id: ?int} Peer ID as soon as the simulated write runs. */
	private function occupy(string $target): object {
		$peer = (object)['id' => null];
		$this->tree->beforeDestination = function (string $path) use ($target, $peer): void {
			if ($path === $target) {
				$peer->id = $this->tree->addFile($path, 'peer bytes');
			}
		};
		return $peer;
	}
}
