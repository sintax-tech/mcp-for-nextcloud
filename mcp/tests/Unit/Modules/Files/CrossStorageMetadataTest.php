<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Files;

use OCA\Mcp\Modules\Files\Integration\CrossStorageMetadata;
use OCP\App\IAppManager;
use OCP\Comments\ICommentsManager;
use OCP\Files\File;
use OCP\ITagManager;
use OCP\ITags;
use OCP\Share\IManager;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;
use PHPUnit\Framework\TestCase;

/** Native metadata failures stay unknown and invisible system tags never enter counts. */
final class CrossStorageMetadataTest extends TestCase {
	/** @return void only user-visible tags count even for an administrator */
	public function testReadsVisibleMetadataWithoutExposingInvisibleTags(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$comments = $this->createMock(ICommentsManager::class);
		$comments->expects(self::once())->method('getNumberOfCommentsForObject')->with('files', '25')->willReturn(4);
		$favorites = $this->createMock(ITagManager::class);
		$store = $this->createMock(ITags::class);
		$store->method('getFavorites')->willReturn(['25']);
		$favorites->expects(self::once())->method('load')->with('files', [], false, 'actor')->willReturn($store);
		$mapper = $this->createMock(ISystemTagObjectMapper::class);
		$mapper->method('getTagIdsForObjects')->with(['25'], 'files')->willReturn(['25' => ['3', '9']]);
		$tags = $this->createMock(ISystemTagManager::class);
		$visible = $this->createMock(ISystemTag::class);
		$visible->method('isUserVisible')->willReturn(true);
		$invisible = $this->createMock(ISystemTag::class);
		$invisible->method('isUserVisible')->willReturn(false);
		$tags->method('getTagsByIds')->willReturn([$visible, $invisible]);
		$shares = $this->createMock(IManager::class);
		$shares->expects(self::exactly(4))->method('getSharesBy')->willReturnCallback(function ($uid, $type, $node, $reshares, $limit): array {
			self::assertSame('actor', $uid);
			self::assertSame(-1, $limit, 'Never report a page limit as a complete count');
			return [new \stdClass()];
		});
		$out = (new CrossStorageMetadata($apps, $comments, $favorites, $tags, $mapper, $shares))->snapshot($this->node(), 'actor');
		self::assertSame(['comments' => 4, 'visibleTags' => 1, 'favorite' => true, 'sharesByActor' => 4], $out);
	}

	/** @return void disabled metadata apps and failed favorites never become zero or false */
	public function testDisabledAppsAndUnknownFavoriteRemainUnknown(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(false);
		$comments = $this->createMock(ICommentsManager::class);
		$comments->expects(self::never())->method('getNumberOfCommentsForObject');
		$tags = $this->createMock(ISystemTagManager::class);
		$mapper = $this->createMock(ISystemTagObjectMapper::class);
		$mapper->expects(self::never())->method('getTagIdsForObjects');
		$favorites = $this->createMock(ITagManager::class);
		$favorites->method('load')->willReturn(null);
		$out = (new CrossStorageMetadata($apps, $comments, $favorites, $tags, $mapper, $this->createMock(IManager::class)))->snapshot($this->node(), 'actor');
		self::assertSame(['comments' => null, 'visibleTags' => null, 'favorite' => null, 'sharesByActor' => null], $out);
	}

	/** @return void metadata failures are independent; an unavailable category must not abort a plan or imply absence */
	public function testEveryNativeQueryFailureStaysUnknown(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$comments = $this->createMock(ICommentsManager::class);
		$comments->method('getNumberOfCommentsForObject')->willThrowException(new \RuntimeException());
		$favorites = $this->createMock(ITagManager::class);
		$favorites->method('load')->willThrowException(new \RuntimeException());
		$mapper = $this->createMock(ISystemTagObjectMapper::class);
		$mapper->method('getTagIdsForObjects')->willThrowException(new \RuntimeException());
		$shares = $this->createMock(IManager::class);
		$shares->method('getSharesBy')->willThrowException(new \RuntimeException());
		$out = (new CrossStorageMetadata($apps, $comments, $favorites, $this->createMock(ISystemTagManager::class), $mapper, $shares))->snapshot($this->node(), 'actor');
		self::assertSame(['comments' => null, 'visibleTags' => null, 'favorite' => null, 'sharesByActor' => null], $out);
	}

	/** @return void Talk being disabled means no room shares, while user/group/link counts remain known */
	public function testMissingTalkProviderDoesNotEraseOtherShareCounts(): void {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$shares = $this->createMock(IManager::class);
		$shares->method('getSharesBy')->willReturnCallback(static function ($uid, $type): array {
			if ($type === \OCP\Share\IShare::TYPE_ROOM) {
				throw new \Exception('No room provider');
			}
			return [new \stdClass()];
		});
		$out = (new CrossStorageMetadata($apps, $this->createMock(ICommentsManager::class), $this->createMock(ITagManager::class),
			$this->createMock(ISystemTagManager::class), $this->createMock(ISystemTagObjectMapper::class), $shares))->snapshot($this->node(), 'actor');
		self::assertSame(3, $out['sharesByActor']);
	}

	/** @return File one already authorized file, without granting metadata APIs another user's identity */
	private function node(): File {
		$node = $this->createMock(File::class);
		$node->method('getId')->willReturn(25);
		return $node;
	}
}
