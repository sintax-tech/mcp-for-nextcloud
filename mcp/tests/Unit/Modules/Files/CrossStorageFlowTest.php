<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Files\Integration\CrossStorageMetadata;
use OCA\Mcp\Modules\Files\Presentation\FilesPlanRenderer;
use OCA\Mcp\Modules\Files\Reorganization\CrossStorageAccess;
use OCA\Mcp\Modules\Files\Reorganization\CrossStoragePlan;
use OCA\Mcp\Modules\Files\Reorganization\MovePlanner;
use OCA\Mcp\Modules\Files\Reorganization\Reorganization;
use OCA\Mcp\Platform\FileAccess\NodeAccessInfo;
use OCA\Mcp\Platform\FileAccess\SharedWriteGuard;
use OCA\Mcp\Tests\Unit\Tools\Files\CopyMovePolicyFixture;
use OCA\Mcp\Tests\Unit\Tools\Files\FilesCatalogWiring;
use OCA\Mcp\Tests\Unit\Tools\Files\FilesToolsTestCase;

/** Exercises the published move and batch flows with fresh admission, native effects and honest receipts. */
final class CrossStorageFlowTest extends FilesToolsTestCase {
	/** @var bool current supplemental grant */
	private bool $crossAllowed = true;

	/** @return void build the ordinary Files graph with the extra permission and native metadata adapters */
	protected function setUp(): void {
		parent::setUp();
		$this->tree->addFolder('/alice/files/Team', ['storageId' => 'team']);
		$this->enabled = ['files_versions', 'files_sharing', 'systemtags', 'comments'];
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('granted')->willReturnCallback(function (string $uid, string $module, string $op): bool {
			self::assertSame(['alice', 'files', 'move_across'], [$uid, $module, $op]);
			return $this->crossAllowed;
		});
		$comments = $this->createMock(\OCP\Comments\ICommentsManager::class);
		$comments->method('getNumberOfCommentsForObject')->willReturn(3);
		$tags = $this->createMock(\OCP\ITagManager::class);
		$personal = $this->createMock(\OCP\ITags::class);
		$personal->method('getFavorites')->willReturn([$this->tree->nodes['/alice/files/Documentos/ata.md']['id']]);
		$tags->method('load')->with('files', [], false, 'alice')->willReturn($personal);
		$metadata = new CrossStorageMetadata($this->apps, $comments, $tags, $this->tagManager, $this->tagMapper, $this->tree->shareManager());
		$access = new NodeAccessInfo($this->users, $this->tree->shareManager());
		$guard = new SharedWriteGuard($access);
		$reorg = FilesCatalogWiring::reorganization($access, $guard, $this->report(), $this->users,
			$this->visibilityGuard, fileTypes: CopyMovePolicyFixture::guard($this),
			crossStorage: new CrossStorageAccess($policy), crossStoragePlan: new CrossStoragePlan($metadata, $this->report(), $this->users));
		$this->module = FilesCatalogWiring::replacing($this->module, [
			Reorganization::class => $reorg,
			MovePlanner::class => new MovePlanner($reorg->copyMoveContext(), $access, $guard, $this->visibilityGuard),
		]);
	}

	/** @return void preview explains removals, every metadata category, unknown versions and the undo limit */
	public function testPreviewListsMeasuredMetadataAndRisksWithoutEffects(): void {
		$plan = $this->plan('files_move', $this->arguments());
		self::assertTrue($plan['crossStorage']);
		self::assertFalse($plan['recoverable']);
		self::assertFalse($plan['undoSupported']);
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
		$out = $this->json('files_move', $this->arguments());
		self::assertTrue($out['idPreserved']);
		self::assertTrue($out['crossStorage']);
		self::assertSame(3, $out['metadataAfter']['comments']);
		self::assertSame(['move /alice/files/Documentos/ata.md /alice/files/Team/ata.md'], $this->tree->ops);
		self::assertArrayNotHasKey('/alice/files/Documentos/ata.md', $this->tree->nodes);
	}

	/** @return void a backend that changes IDs is reported honestly too */
	public function testChangedIdIsMeasuredInTheReceipt(): void {
		$this->tree->afterMove = function (string $from, string $to): void { $this->tree->nodes[$to]['id'] = 5000; };
		$out = $this->json('files_move', $this->arguments());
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
		$out = $this->json('files_move', $this->arguments());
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
		$out = $this->json('files_move', $this->arguments());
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
		$run = $this->json('files_move_batch', $args);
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
		$out = $this->json('files_move_batch', $args);
		self::assertFalse($out['failed']['sourcePresent']);
		self::assertTrue($out['failed']['destinationPresent']);
		self::assertNull($out['failed']['destinationComplete']);
		self::assertCount(1, $out['not_attempted']);
		self::assertCount(1, $this->tree->ops);
		self::assertSame('untouched', $this->tree->nodes['/alice/files/second.txt']['content']);
	}

	/** @return array{from:string,to:string} one cross-storage move */
	private function arguments(): array {
		return ['from' => '/Documentos/ata.md', 'to' => '/Team/ata.md'];
	}
}
