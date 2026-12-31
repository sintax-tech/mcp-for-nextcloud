<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Modules\Files\Presentation\FilesPlanRenderer;

/** Exercises the published move and batch flows with fresh admission, native effects and honest receipts. */
final class CrossStorageFlowTest extends CrossStorageTestCase {

	/** @return void preview explains removals, every metadata category, unknown versions and the undo limit */
	public function testPreviewListsMeasuredMetadataAndRisksWithoutEffects(): void {
		$plan = $this->plan('files_move', $this->arguments());
		self::assertTrue($plan['crossStorage']);
		self::assertFalse($plan['recoverable']);
		self::assertArrayNotHasKey('undoSupported', $plan);
		self::assertStringNotContainsString('files_undo_batch', implode(' ', $plan['warnings']));
		self::assertSame(['versions' => null, 'comments' => 3, 'visibleTags' => 0, 'favorite' => true, 'sharesByActor' => 0], $plan['metadataBefore']);
		$text = FilesPlanRenderer::render('files_move', $plan);
		foreach (['trash', 'partial copy', 'Deck', 'Talk', 'Earlier versions', 'Could not be read', 'Comments: 3', 'Visible tags: 0', 'Your favorite: Yes'] as $warning) {
			self::assertStringContainsString($warning, $text);
		}
		self::assertStringNotContainsString('version goes along', $text);
		self::assertSame([], $this->tree->ops);
	}

	/** @return void the receipt measures the actual preserved ID rather than promising a new one */
	public function testConfirmationUsesOneNativeMoveAndMeasuresItsId(): void {
		$out = $this->json('files_move', $this->arguments() + ['confirm_shared' => true]);
		self::assertTrue($out['idPreserved']);
		self::assertTrue($out['crossStorage']);
		self::assertSame(3, $out['metadataAfter']['comments']);
		self::assertSame(['move /alice/files/Documentos/ata.md /alice/files/Team/ata.md'], $this->tree->ops);
		self::assertArrayNotHasKey('/alice/files/Documentos/ata.md', $this->tree->nodes);
	}

	/** @return void a backend that changes IDs is reported honestly too */
	public function testChangedIdIsMeasuredInTheReceipt(): void {
		$this->tree->afterMove = function (string $from, string $to): void { $this->tree->nodes[$to]['id'] = 5000; };
		$out = $this->json('files_move', $this->arguments() + ['confirm_shared' => true]);
		self::assertFalse($out['idPreserved']);
		self::assertSame(5000, $out['idAfter']);
		self::assertFalse($out['metadataAfter']['favorite']);
	}

	/** @return void revocation between preview and effect leaves the entire tree untouched */
	public function testRevocationBetweenPreviewAndConfirmationStopsTheMove(): void {
		$this->plan('files_move', $this->arguments());
		$this->crossAllowed = false;
		self::assertStringContainsString('administrator', $this->failure('files_move', $this->arguments()));
		self::assertSame([], $this->tree->ops);
	}

	/** @return void a native error gets one attempt and reports a created destination without cleanup */
	public function testFailureAfterNativeEffectReportsBothPathsWithoutRetryOrCleanup(): void {
		$this->tree->afterMove = static function (): void { throw new \RuntimeException('secret path'); };
		$out = $this->json('files_move', $this->arguments() + ['confirm_shared' => true]);
		self::assertFalse($out['success']);
		self::assertFalse($out['sourcePresent']);
		self::assertTrue($out['destinationPresent']);
		self::assertNull($out['destinationComplete']);
		self::assertCount(1, $this->tree->ops);
		self::assertStringNotContainsString('secret path', json_encode($out));
	}

	/** @return void a failure before effect keeps the source and reports no destination */
	public function testFailureBeforeNativeEffectReportsSourceStillPresent(): void {
		$this->tree->failMove = ['/alice/files/Documentos/ata.md'];
		$out = $this->json('files_move', $this->arguments() + ['confirm_shared' => true]);
		self::assertTrue($out['sourcePresent']);
		self::assertFalse($out['destinationPresent']);
		self::assertCount(1, $this->tree->ops);
	}

	/** @return void batch warning includes each crossing, and undo refuses without moving or deleting */
	public function testBatchRecordsCrossStorageAndRefusesUndo(): void {
		$args = ['moves' => [$this->arguments()], 'mkdirs' => []];
		$plan = $this->plan('files_move_batch', $args);
		self::assertCount(1, $plan['crossStorageMoves']);
		self::assertStringContainsString('partial copy', FilesPlanRenderer::render('files_move_batch', $plan));
		$run = $this->json('files_move_batch', $args + ['confirm_shared' => true]);
		self::assertSame(0, $run['undos']);
		self::assertTrue($run['moved'][0]['crossStorage']);
		self::assertSame($this->tree->nodes['/alice/files/Team/ata.md']['id'], $run['moved'][0]['toId']);
		$undoPlan = $this->plan('files_undo_batch', ['batch_id' => $run['batch_id']]);
		self::assertFalse($undoPlan['ok']);
		self::assertFalse($undoPlan['recoverable']);
		self::assertFalse($undoPlan['undoSupported']);
		self::assertSame([], $undoPlan['removed_dirs']);
		$ops = $this->tree->ops;
		$undo = $this->json('files_undo_batch', ['batch_id' => $run['batch_id']]);
		self::assertSame(0, $undo['undone']);
		self::assertStringContainsString('cannot be undone', $undo['conflicts'][0]['reason']);
		self::assertSame($ops, $this->tree->ops);
	}

	/** @return void one denied crossing prevents all batch effects, including folder creation */
	public function testDeniedCrossingBlocksTheWholeBatch(): void {
		$this->crossAllowed = false;
		$args = ['moves' => [$this->arguments()], 'mkdirs' => ['/New']];
		$plan = $this->plan('files_move_batch', $args);
		self::assertCount(1, $plan['denied']);
		self::assertFalse($plan['ok']);
		self::assertStringContainsString('without permission', $this->failure('files_move_batch', $args));
		self::assertSame([], $this->tree->ops);
	}

	/** @return void outside-personal confirmation remains cumulative and includes the storage warning */
	public function testSharedConfirmationStillRequiredAfterTheAdditionalGrant(): void {
		$this->tree->mountPath = '/alice/files/Team';
		$this->tree->nodes['/alice/files/Team']['scope'] = 'team';
		$out = $this->json('files_move', $this->arguments());
		self::assertTrue($out['requiresConfirmation']);
		self::assertTrue($out['crossStorage']);
		self::assertNotEmpty($out['warnings']);
		self::assertSame([], $this->tree->ops);
		$out = $this->json('files_move', $this->arguments() + ['confirm_shared' => true]);
		self::assertArrayHasKey('idAfter', $out);
	}

	/** @return void an exclusion tag on the source ancestor still refuses before native effects */
	public function testHiddenAncestorStillRefusesAnAdmittedCrossStorageMove(): void {
		$mapper = $this->createMock(\OCP\SystemTag\ISystemTagObjectMapper::class);
		$hidden = $this->tree->nodes['/alice/files/Documentos']['id'];
		$mapper->method('getTagIdsForObjects')->willReturnCallback(static fn (array $ids): array => array_combine($ids,
			array_map(static fn ($id): array => (int)$id === $hidden ? ['999'] : [], $ids)));
		$this->config->app['mcp'][\OCA\Mcp\Access\Visibility\VisibilityGuard::CONFIG_KEY] = '["999"]';
		$this->visibilityGuard = new \OCA\Mcp\Access\ResourceScope\FilesAccessGuard($this->config->mock($this), $mapper, $this->visibilityRoot());
		$this->setUp();
		self::assertSame(\OCA\Mcp\Platform\FileAccess\CommonMessages::notFound(), $this->failure('files_move', $this->arguments()));
		self::assertSame([], $this->tree->ops);
	}

	/** @return void a partial batch reports the failed crossing and leaves later items unattempted */
	public function testPartialBatchReportsObservedStateAndDoesNotContinue(): void {
		$this->tree->addFile('/alice/files/second.txt', 'untouched');
		$this->tree->afterMove = static function (): void { throw new \RuntimeException('private detail'); };
		$args = ['moves' => [$this->arguments(), ['from' => '/second.txt', 'to' => '/Team/second.txt']]];
		$out = $this->json('files_move_batch', $args + ['confirm_shared' => true]);
		self::assertFalse($out['failed']['sourcePresent']);
		self::assertTrue($out['failed']['uncertain']);
		self::assertArrayNotHasKey('outcome', $out);
		self::assertTrue($out['failed']['destinationPresent']);
		self::assertNull($out['failed']['destinationComplete']);
		self::assertCount(1, $out['not_attempted']);
		self::assertCount(1, $this->tree->ops);
		self::assertSame('untouched', $this->tree->nodes['/alice/files/second.txt']['content']);
	}

	/** @return void between storages the original goes after the copy, so a lock or a denial there proves nothing */
	public function testARefusalBetweenStoragesIsUncertain(): void {
		foreach ([new \OCP\Lock\LockedException('private path'), new \OCP\Files\NotPermittedException('private detail')] as $refusal) {
			$this->setUp();
			$this->tree->afterMove = static function () use ($refusal): void { throw $refusal; };
			$out = $this->json('files_move_batch', ['moves' => [$this->arguments()], 'confirm_shared' => true]);
			self::assertTrue($out['failed']['uncertain'], $refusal::class);
			self::assertArrayNotHasKey('outcome', $out);
		}
	}
}
