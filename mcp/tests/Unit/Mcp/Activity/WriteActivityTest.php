<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Mcp\Activity;

use OCA\Mcp\Mcp\Activity\{ActivityReference, WriteActivity};
use OCP\Security\ICrypto;
use OCA\Mcp\Mcp\Activity\WriteActivitySetting;
use OCA\Mcp\Mcp\Activity\WriteOutcomeReader;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Tests\Unit\InMemoryAppConfig;
use OCP\Activity\IEvent;
use OCP\Activity\IManager;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** One event per write, for the account that made it, without anything of the user's data. */
final class WriteActivityTest extends TestCase {
	private const TOOL = ['name' => 'deck_edit_card', 'module' => 'deck'];

	public function testAWriteIsPublishedToItsActorWithOnlyTheToolTheModuleAndTheOutcome(): void {
		$calls = [];
		$event = $this->event($calls);
		$manager = $this->createMock(IManager::class);
		$manager->expects($this->once())->method('generateEvent')->willReturn($event);
		$manager->expects($this->once())->method('publish')->with($event);

		$this->activity($manager)->record(self::TOOL, 'alice', ToolResult::json(['id' => 7, 'title' => 'Secret title', 'url' => 'https://cloud.test/7']));

		self::assertSame([
			'setApp' => ['mcp'], 'setType' => ['mcp_write'], 'setAuthor' => ['alice'], 'setAffectedUser' => ['alice'], 'setTimestamp' => [1700000000],
			'setSubject' => ['written', ['tool' => 'deck_edit_card', 'module' => 'deck']], 'setGenerateNotification' => [false],
		], $calls);
	}

	#[DataProvider('references')]
	public function testPublicationSealsOnlyTheMappedConfirmedIdentity(array $receipt, bool $encrypts, bool $fails = false): void {
		$calls = [];
		$event = $this->event($calls);
		$manager = $this->createMock(IManager::class);
		$manager->method('generateEvent')->willReturn($event);
		$manager->expects($this->once())->method('publish')->with($event);
		$crypto = $this->createMock(ICrypto::class);
		$seal = $crypto->expects($encrypts ? $this->once() : $this->never())->method('encrypt');
		if ($encrypts) {
			$seal->with('["mcp_activity_v1","alice","deck_edit_card","card",7,null]');
			if ($fails) $seal->willThrowException(new \RuntimeException('Encryption unavailable'));
			else $seal->willReturn('sealed');
		}
		$definition = self::TOOL + ['activityTarget' => [['kind' => 'card', 'id' => 'item.id']]];
		$this->activity($manager, references: new ActivityReference($crypto))->record($definition, 'alice',
			ToolResult::json($receipt + ['title' => 'Secret title', 'url' => 'https://cloud.test/credential', 'id' => 99]));
		$params = ['tool' => 'deck_edit_card', 'module' => 'deck'];
		if ($encrypts && !$fails) $params[ActivityReference::PARAMETER] = 'sealed';
		self::assertSame([isset($receipt['partial']) ? 'incomplete' : 'written', $params], $calls['setSubject']);
		self::assertArrayNotHasKey('setObject', $calls);
		self::assertArrayNotHasKey('setLink', $calls);
	}

	/** @return iterable<string,array{array,bool,bool?}> Receipt evidence and failure cases. */
	public static function references(): iterable {
		yield 'confirmed' => [['item' => ['id' => 7]], true];
		yield 'encryption failure' => [['item' => ['id' => 7]], true, true];
		yield 'incomplete' => [['item' => ['id' => 7], 'partial' => true], false];
		yield 'missing exact field' => [[], false];
		yield 'invalid ID' => [['item' => ['id' => 'https://cloud.test/share']], false];
		yield 'native call failed' => [['item' => ['id' => 7], 'attemptFailed' => true], false];
	}

	public function testAnUnexpectedFailureIsPublishedAsIncomplete(): void {
		$calls = [];
		$manager = $this->createMock(IManager::class);
		$manager->method('generateEvent')->willReturn($this->event($calls));
		$manager->expects($this->once())->method('publish');

		$this->activity($manager)->record(self::TOOL, 'alice', new \RuntimeException('Secret title'));

		self::assertSame(['incomplete', ['tool' => 'deck_edit_card', 'module' => 'deck']], $calls['setSubject']);
	}

	public function testNothingIsPublishedWhenNothingWasWrittenOrTheSwitchIsOff(): void {
		$manager = $this->createMock(IManager::class);
		$manager->expects($this->never())->method('generateEvent');
		$manager->expects($this->never())->method('publish');

		$this->activity($manager)->record(self::TOOL, 'alice', ToolResult::json(['changed' => false]));
		$this->activity($manager)->record(self::TOOL, 'alice', new ToolFailure('Not allowed.'));
		$this->activity($manager, false)->record(self::TOOL, 'alice', ToolResult::json(['id' => 7]));
		$this->activity($manager, null)->record(self::TOOL, 'alice', ToolResult::json(['id' => 7]));
	}

	public function testAFailedPublicationLeavesOneWarningWithoutPrivateData(): void {
		$manager = $this->createMock(IManager::class);
		$manager->method('generateEvent')->willThrowException(new \RuntimeException('Secret title'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->anything(), $this->callback(static function (array $context): bool {
			self::assertSame(['app', 'tool', 'exception'], array_keys($context));
			self::assertStringNotContainsString('Secret', (string)json_encode($context));
			return true;
		}));

		$this->activity($manager, true, $logger)->record(self::TOOL, 'alice', ToolResult::json(['id' => 7, 'title' => 'Secret title']));
	}

	/** Without the Activity app the answer is not even read: a value that breaks when encoded proves it. */
	public function testNothingIsReadOrPublishedWithoutTheActivityApp(): void {
		$manager = $this->createMock(IManager::class);
		$manager->expects($this->never())->method('generateEvent');
		$read = false;
		$answer = ['structuredContent' => new class($read) implements \JsonSerializable {
			public function __construct(private bool &$read) {}
			public function jsonSerialize(): array {
				$this->read = true;
				return [];
			}
		}];

		$this->activity($manager, installed: false)->record(self::TOOL, 'alice', $answer);
		self::assertFalse($read);
		$this->activity($this->createMock(IManager::class))->record(self::TOOL, 'alice', $answer);
		self::assertTrue($read);
	}

	public function testALogThatFailsTooNeverReachesTheCaller(): void {
		$manager = $this->createMock(IManager::class);
		$manager->method('generateEvent')->willThrowException(new \RuntimeException('Activity is broken'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->willThrowException(new \RuntimeException('The log is broken'));

		$this->activity($manager, true, $logger)->record(self::TOOL, 'alice', ToolResult::json(['id' => 7]));
	}

	/** @param bool|null $enabled state of the switch, or null for an installation that never touched it */
	private function activity(IManager $manager, ?bool $enabled = true, ?LoggerInterface $logger = null, bool $installed = true, ?ActivityReference $references = null): WriteActivity {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForAnyone')->with('activity')->willReturn($installed);
		$setting = new WriteActivitySetting((new InMemoryAppConfig())->worker($this));
		if ($enabled !== null) {
			$setting->setEnabled($enabled);
		}
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1700000000);
		return new WriteActivity($setting, new WriteOutcomeReader(), $manager, $apps, $time, $logger ?? $this->createMock(LoggerInterface::class), $references);
	}

	/**
	 * @param array<string, list<mixed>> $calls filled with every setter the publisher calls
	 * @return IEvent event that records its setters
	 */
	private function event(array &$calls): IEvent {
		$event = $this->createMock(IEvent::class);
		foreach (get_class_methods(IEvent::class) as $method) {
			if (str_starts_with($method, 'set')) {
				$event->method($method)->willReturnCallback(static function (mixed ...$arguments) use (&$calls, $method, $event): IEvent {
					$calls[$method] = $arguments;
					return $event;
				});
			}
		}
		return $event;
	}
}
