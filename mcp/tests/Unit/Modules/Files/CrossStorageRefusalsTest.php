<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Access\FileTypes\FileWritePolicy;
use OCA\Mcp\Access\FileTypes\FileTypeMessages;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Modules\Files\Presentation\FilesPlanRenderer;
use OCA\Mcp\Tests\Unit\Tools\Files\CopyMovePolicyFixture;
use PHPUnit\Framework\Attributes\DataProvider;

/** Scope and typed failures must survive destination-dependent admission through the real tool registry. */
final class CrossStorageRefusalsTest extends CrossStorageTestCase {
	/** @return iterable<string,array{string,bool}> single and batch at both confirmation boundaries */
	public static function calls(): iterable {
		foreach (['files_move', 'files_move_batch'] as $tool) {
			foreach ([false, true] as $confirm) {
				yield $tool . ($confirm ? '-confirm' : '-plan') => [$tool, $confirm];
			}
		}
	}

	/** @param string $tool published write @param bool $confirm true effect or false plan @return void an unknown supplemental policy is unavailable at the tool boundary */
	#[DataProvider('calls')]
	public function testUnreadableSupplementalPolicyIsUnavailable(string $tool, bool $confirm): void {
		$this->crossUnavailable = true;
		$args = $tool === 'files_move' ? $this->arguments() : ['moves' => [$this->arguments()], 'mkdirs' => ['/new']];
		$this->expectException(PolicyUnavailable::class);
		try {
			$this->registryCall($tool, $args + ['confirm' => $confirm, 'confirm_shared' => true]);
		} finally {
			self::assertSame([], $this->tree->ops);
		}
	}

	/** @return iterable<string,array{string,bool}> both directions for unsupported storage classes */
	public static function unsupported(): iterable {
		foreach (['external', 'shared', 'federated'] as $kind) {
			foreach ([false, true] as $source) {
				yield $kind . ($source ? '-source' : '-destination') => [$kind, $source];
			}
		}
	}

	/** @param string $kind unapproved mount kind @param bool $source whether unsupported storage is the source @return void unsupported storages are refused before asking for an irrelevant grant */
	#[DataProvider('unsupported')]
	public function testUnsupportedStoragesStayDeniedRegardlessOfTheGrant(string $kind, bool $source): void {
		$scope = $kind === 'federated' ? 'shared' : $kind;
		$this->tree->addFolder('/alice/files/Other', ['scope' => $scope, 'storageId' => $kind]);
		$this->tree->addFile('/alice/files/Other/input.md', 'not movable', 'text/markdown', ['scope' => $scope, 'storageId' => $kind]);
		$args = $source ? ['from' => '/Other/input.md', 'to' => '/Documentos/moved.md'] : ['from' => '/Documentos/ata.md', 'to' => '/Other/moved.md'];
		foreach ([false, true] as $granted) {
			$this->crossAllowed = $granted;
			foreach ([false, true] as $confirm) {
				$result = $this->registryCall('files_move', $args + ['confirm' => $confirm, 'confirm_shared' => true]);
				self::assertTrue($result['isError'] ?? false, 'Unsupported storage must remain a tool refusal');
				self::assertStringContainsString('not supported', $result['content'][0]['text']);
				self::assertStringNotContainsString('requires the administrator', $result['content'][0]['text']);
			}
		}
		self::assertSame([], $this->tree->ops);
	}

	/** @return void the late type-policy check keeps its refusal message and MCP error flag */
	public function testLateTypeDenialRemainsAnErrorWithItsReason(): void {
		$fixture = CopyMovePolicyFixture::forTest($this);
		$fixture->reads = [FileWritePolicy::defaults(), array_replace(FileWritePolicy::defaults(), ['mode' => 'allowlist', 'extensions' => []])];
		$result = $this->registryCall('files_move', $this->arguments() + ['confirm' => true, 'confirm_shared' => true]);
		self::assertTrue($result['isError'] ?? false);
		self::assertSame(FileTypeMessages::denied(), $result['content'][0]['text']);
		self::assertSame([], $this->tree->ops);
	}

	/** @return void a policy that becomes unreadable at the sink stays unavailable, never a successful receipt */
	public function testLateUnreadableTypePolicyRemainsUnavailable(): void {
		$fixture = CopyMovePolicyFixture::forTest($this);
		$fixture->reads = [FileWritePolicy::defaults(), ['version' => 99]];
		$result = $this->registryCall('files_move', $this->arguments() + ['confirm' => true, 'confirm_shared' => true]);
		self::assertTrue($result['isError'] ?? false);
		self::assertSame(FileTypeMessages::unavailable(), $result['content'][0]['text']);
		self::assertSame([], $this->tree->ops);
	}

	/** @return void native lock refusals remain explained errors */
	public function testNativeLockKeepsItsReasonAndErrorFlag(): void {
		$id = $this->tree->nodes['/alice/files/Documentos/ata.md']['id'];
		$lock = new \OCA\Mcp\Tests\Unit\Platform\FileAccess\FakeLock($id, \OCP\Files\Lock\ILock::TYPE_USER, 'pedro');
		$this->tree->throwOnMove['/alice/files/Documentos/ata.md'] = \OCA\Mcp\Tests\Unit\Platform\FileAccess\FakeLockManager::refusal($lock);
		$result = $this->registryCall('files_move', $this->arguments() + ['confirm' => true, 'confirm_shared' => true]);
		self::assertTrue($result['isError'] ?? false);
		self::assertStringContainsString('locked', $result['content'][0]['text']);
		self::assertCount(1, $this->tree->ops);
	}

	/** @return void a partial native failure is a measured MCP error and never exposes an internal exception message */
	public function testNativePartialFailureIsAnError(): void {
		$this->tree->afterMove = static function (): void { throw new \RuntimeException('/secret/path'); };
		$result = $this->registryCall('files_move', $this->arguments() + ['confirm' => true, 'confirm_shared' => true]);
		self::assertTrue($result['isError'] ?? false);
		$out = json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
		self::assertFalse($out['sourcePresent']);
		self::assertTrue($out['destinationPresent']);
		self::assertNotEmpty($out['reason']);
		self::assertStringNotContainsString('/secret/path', json_encode($out));
	}

	/** @return void a crossing blocks undo for all items, including an ordinary same-storage move */
	public function testMixedBatchUndoRefusesEveryEffect(): void {
		$this->tree->addFile('/alice/files/ordinary.md', 'same storage');
		$args = ['moves' => [['from' => '/ordinary.md', 'to' => '/Documentos/ordinary.md'], $this->arguments()], 'mkdirs' => []];
		$run = $this->json('files_move_batch', $args + ['confirm_shared' => true]);
		self::assertCount(2, $run['moved']);
		$plan = $this->plan('files_undo_batch', ['batch_id' => $run['batch_id']]);
		self::assertFalse($plan['ok']);
		self::assertStringContainsString('whole batch', $plan['message']);
		self::assertStringContainsString('cannot be undone', FilesPlanRenderer::render('files_undo_batch', $plan));
		$before = $this->tree->nodes;
		$ops = $this->tree->ops;
		$result = $this->json('files_undo_batch', ['batch_id' => $run['batch_id']]);
		self::assertSame(0, $result['undone']);
		self::assertSame($before, $this->tree->nodes);
		self::assertSame($ops, $this->tree->ops);
	}
}
