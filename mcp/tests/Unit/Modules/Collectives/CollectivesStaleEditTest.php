<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Collectives;

use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\Collectives\Integration\CollectivesCapabilities;
use OCA\Mcp\Tests\Integration\Support\{OAuthRefusal, ToolReply};
use OCA\Mcp\Tests\Unit\Contract\Oracle\EffectsGate;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** The OAuth scene's equal-size concurrent edit through the real protocol over native doubles, without wall-clock timing. */
final class CollectivesStaleEditTest extends TestCase {
	private const TOOL = 'collectives_edit';
	private const ORIGINAL = "# Q3 OAuth\nRevised.\nSecond.";
	private const CONCURRENT = 'Q3 native concurrent change';
	private const PATH = CollectivesScene::ROOT . '/Guide.md';
	private EffectsGate $gate;

	/** @return void The native scene and the actual protocol, grant, plan and edit implementations. */
	protected function setUp(): void {
		$this->gate = new EffectsGate($this);
		$rig = new CollectivesRig($this);
		$rig->realPolicy = $this->gate->policy();
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('4.7.1');
		$apps->method('isEnabledForAnyone')->willReturn(true);
		$logger = $this->createMock(LoggerInterface::class);
		$native = new CollectivesCapabilities($apps, 35, static fn (): bool => true);
		$this->gate->serve(fn (): array => [$rig->module()], static fn (): CapabilityRegistry => new CapabilityRegistry([$native], $logger));
		CollectivesScene::$tree->nodes[self::PATH]['content'] = self::ORIGINAL;
		CollectivesScene::$tree->nodes[self::PATH]['etag'] = self::nativeEtag(1759200000);
	}

	/** @return array<string,array{bool}> Same inode/device/size, either within one native mtime second or across it. */
	public static function timings(): array {
		return ['same second, unchanged etag' => [false], 'next second, changed etag' => [true]];
	}

	/** @return array<string,mixed> The integration scene's append before its native concurrent change. */
	private function arguments(): array {
		return ['collective_id' => 7, 'page_id' => CollectivesScene::$ids['Guide.md'], 'append' => 'Must not run stale.'];
	}

	/** @param bool $later Whether the native write crosses an mtime second. @return void Neither accepted stale response writes; a fresh approved plan remains usable. */
	#[DataProvider('timings')]
	public function testConcurrentEditNeverWritesEvenWhenTheNativeEtagStaysTheSame(bool $later): void {
		self::assertSame(27, strlen(self::ORIGINAL));
		self::assertSame(strlen(self::ORIGINAL), strlen(self::CONCURRENT));
		$args = $this->arguments();
		$plan = $this->call($args)->structured();
		CollectivesScene::$tree->nodes[self::PATH]['content'] = self::CONCURRENT;
		CollectivesScene::$tree->nodes[self::PATH]['etag'] = self::nativeEtag(1759200000 + (int)$later);
		$before = CollectivesScene::$tree->nodes;
		$reply = $this->call($args + ['confirm' => true, 'etag' => $plan['etag'], 'plan_state' => $plan['plan_state']]);
		if ($later) {
			OAuthRefusal::toolText($reply, 'The page changed since it was read; nothing was written.');
		} else {
			OAuthRefusal::replanned($reply, self::TOOL, $plan['plan_state']);
			self::assertSame($plan['etag'], $reply->structured()['etag']);
			self::assertStringContainsString(self::CONCURRENT, $reply->structured()['diff']);
		}
		self::assertSame($before, CollectivesScene::$tree->nodes);
		self::assertSame([], CollectivesScene::$tree->ops, 'A stale confirmation never calls putContent');
		self::assertSame(self::CONCURRENT, CollectivesScene::$tree->nodes[self::PATH]['content']);
		// Positive control: only a freshly observed and approved plan may append once.
		$fresh = $this->call($args)->structured();
		$done = $this->call($args + ['confirm' => true, 'etag' => $fresh['etag'], 'plan_state' => $fresh['plan_state']]);
		self::assertTrue($done->ok());
		self::assertSame('applied', $done->json()['status']);
		self::assertSame(self::CONCURRENT . "\nMust not run stale.", CollectivesScene::$tree->nodes[self::PATH]['content']);
		self::assertSame(['write ' . self::PATH], CollectivesScene::$tree->ops);
		$this->assertNotAReplan($done, $plan['plan_state']);
	}

	/** @return void Neither the old preview nor a refusal is a newly approved state. */
	public function testReplanAssertionRejectsTheOldPreviewAndAnUnrelatedError(): void {
		$args = $this->arguments();
		$preview = $this->call($args);
		$state = $preview->structured()['plan_state'];
		$this->assertNotAReplan($preview, $state);
		$refusal = $this->call($args + ['confirm' => true, 'etag' => 'stale', 'plan_state' => $state]);
		OAuthRefusal::tool($refusal);
		$this->assertNotAReplan($refusal, $state);
		self::assertSame([], CollectivesScene::$tree->ops);
	}

	/** @param ToolReply $reply A receipt, old preview or error. @param string $state Old approval. @return void The integration assertion must not turn this response into a successful negative proof. */
	private function assertNotAReplan(ToolReply $reply, string $state): void {
		try {
			OAuthRefusal::replanned($reply, self::TOOL, $state);
		} catch (AssertionFailedError) {
			return;
		}
		self::fail('The stale-edit assertion accepted something other than a new approval plan');
	}

	/** @param int $mtime Native local-storage mtime. @return string Nextcloud 35.0.1 Local::calculateEtag uses mtime, inode, device and size, not content. */
	private static function nativeEtag(int $mtime): string {
		return md5((string)$mtime . '12345' . '7' . strlen(self::CONCURRENT));
	}

	/** @param array<string,mixed> $arguments Protocol arguments. @return ToolReply The real protocol envelope, including its actual error/plan type. */
	private function call(array $arguments): ToolReply {
		$reply = $this->gate->call(self::TOOL, $arguments);
		$raw = json_encode($reply['body'], JSON_THROW_ON_ERROR);
		return new ToolReply($reply['status'], json_decode($raw, true, flags: JSON_THROW_ON_ERROR), $raw);
	}

	/** @return void A change between the last read and the write, with the same etag, is refused and kept; it is not reported as an attempt that may have failed halfway. */
	public function testAChangeRightBeforeTheWriteIsNeverOverwritten(): void {
		$args = $this->arguments();
		$plan = $this->call($args)->structured();
		CollectivesScene::$tree->beforeWrite = static fn () => CollectivesScene::$tree->nodes[self::PATH]['content'] = self::CONCURRENT;
		$reply = $this->call($args + ['confirm' => true, 'etag' => $plan['etag'], 'plan_state' => $plan['plan_state']]);
		OAuthRefusal::toolText($reply, \OCA\Mcp\Platform\FileAccess\CommonMessages::conflict());
		self::assertSame([self::CONCURRENT, []], [CollectivesScene::$tree->nodes[self::PATH]['content'], CollectivesScene::$tree->ops]);
	}

	/** @return void A server that wrote without asking the check answers a structured uncertain receipt, neither applied nor an error. */
	public function testAWriteWithoutTheCheckIsAnUncertainReceipt(): void {
		$args = $this->arguments();
		$plan = $this->call($args)->structured();
		CollectivesScene::$tree->writeSignal = false;
		$reply = $this->call($args + ['confirm' => true, 'etag' => $plan['etag'], 'plan_state' => $plan['plan_state']]);
		self::assertTrue($reply->ok(), $reply->describe());
		$receipt = $reply->json();
		self::assertSame(['uncertain', true, $receipt['requested']['content_sha256']], [$receipt['status'], $receipt['nativeCallAttempted'], $receipt['observed']['content_sha256']]);
		self::assertStringContainsString('could not be confirmed', $receipt['message']);
		self::assertSame(['write ' . self::PATH], CollectivesScene::$tree->ops);
	}

	/** @return void A page that is locked when it is read back leaves the same uncertain receipt, without what was observed. */
	public function testAnUncheckedWriteThatCannotBeReadBackIsStillAnUncertainReceipt(): void {
		$args = $this->arguments();
		$plan = $this->call($args)->structured();
		$tree = CollectivesScene::$tree;
		$tree->writeSignal = false;
		$tree->afterWrite = static function () use ($tree): void {
			$tree->afterContentRead = static fn () => throw new \OCP\Lock\LockedException('/private/page');
		};
		$reply = $this->call($args + ['confirm' => true, 'etag' => $plan['etag'], 'plan_state' => $plan['plan_state']]);
		self::assertTrue($reply->ok(), $reply->describe());
		$receipt = $reply->json();
		self::assertSame('uncertain', $receipt['status']);
		self::assertArrayNotHasKey('observed', $receipt);
		self::assertStringContainsString('could not be confirmed', $receipt['message']);
		self::assertSame(['write ' . self::PATH], $tree->ops);
	}

	/** @return void Without the server's locking the plan and the confirmed call refuse alike. */
	public function testWithoutNativeLockingNothingIsPlannedOrWritten(): void {
		$args = $this->arguments();
		$plan = $this->call($args)->structured();
		CollectivesScene::$tree->fileLocking = false;
		foreach ([[], ['confirm' => true, 'etag' => $plan['etag'], 'plan_state' => $plan['plan_state']]] as $extra) {
			OAuthRefusal::toolText($this->call($args + $extra), \OCA\Mcp\Modules\Files\Presentation\EditingMessages::lockingUnavailable());
		}
		self::assertSame([self::ORIGINAL, []], [CollectivesScene::$tree->nodes[self::PATH]['content'], CollectivesScene::$tree->ops]);
	}
}
