<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Mcp\Audit;

use OCA\Mcp\Mcp\Activity\WriteOutcome;
use OCA\Mcp\Mcp\Activity\WriteOutcomeReader;
use OCA\Mcp\Mcp\Audit\WriteAudit;
use OCA\Mcp\Mcp\Audit\WriteAuditSetting;
use OCA\Mcp\Mcp\Confirmation\ConfirmationAudit;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Tools\Results\UncertainWriteFailure;
use OCA\Mcp\Tests\Unit\InMemoryAppConfig;
use OCA\Mcp\Tests\Unit\Mcp\Activity\WriteSignals;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\Log\Audit\CriticalActionPerformedEvent;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** One audit entry per write, with the account and the tool, and without anything of the user's data. */
final class WriteAuditTest extends TestCase {
	private const TOOL = ['name' => 'deck_edit_card', 'module' => 'deck'];

	/** @var list<CriticalActionPerformedEvent> dispatched events, in order */
	private array $events = [];

	public function testAWriteIsOneLineWithTheAccountTheToolTheModuleAndTheResult(): void {
		$audit = $this->audit();
		$audit->record(self::TOOL, 'alice', ToolResult::json(['id' => 7, 'title' => 'Secret title', 'url' => 'https://cloud.test/s/Secret']));
		$audit->record(self::TOOL, 'bob', new UncertainWriteFailure('Secret title'));
		$audit->record(self::TOOL, 'bob', new \RuntimeException('Secret title'));
		self::assertSame([
			'MCP write finished for alice: tool=deck_edit_card module=deck result=written',
			'MCP write finished for bob: tool=deck_edit_card module=deck result=incomplete',
			'MCP write finished for bob: tool=deck_edit_card module=deck result=incomplete',
		], $this->lines());
		self::assertStringNotContainsString('Secret', serialize($this->events));
	}

	public function testOnlyAConfirmedMappedTargetAddsItsTypeAndId(): void {
		$audit = $this->audit();
		$event = ['name' => 'calendar_update_event', 'module' => 'calendar', 'activityTarget' => [['kind' => 'event', 'id' => 'uid', 'calendar' => 'calendar']]];
		$receipt = ['uid' => 'event-42', 'calendar' => '/private/calendar', 'title' => 'Secret', 'url' => 'https://cloud.test/Secret'];
		$audit->record($event, 'alice', ToolResult::json($receipt));
		$audit->record($event, 'alice', ToolResult::json(['partial' => true] + $receipt));
		$audit->record($event, 'alice', ToolResult::json(['uid' => '/private/file'] + $receipt));
		self::assertSame([
			'MCP write finished for alice: tool=calendar_update_event module=calendar result=written item_type=event item_id=event-42',
			'MCP write finished for alice: tool=calendar_update_event module=calendar result=incomplete',
			'MCP write finished for alice: tool=calendar_update_event module=calendar result=written',
		], $this->lines());
		self::assertStringNotContainsString('private', serialize($this->events));
		self::assertStringNotContainsString('Secret', serialize($this->events));
	}

	/** The rules of the Activity events decide here too, so the two records never disagree on what was written. */
	public function testEverySignalOfAWriteIsRecordedAsTheActivityReadsIt(): void {
		foreach (WriteSignals::SIGNALS as $signal => [$outcome, $receipt]) {
			$this->events = [];
			$this->audit()->record(self::TOOL, 'alice', ToolResult::json($receipt + ['id' => 1]));
			$results = array_map(static fn (CriticalActionPerformedEvent $event): string => $event->getParameters()['result'], $this->events);
			self::assertSame($outcome === WriteOutcome::Nothing ? [] : [$outcome->value], $results, $signal);
		}
	}

	public function testNothingIsRecordedWhenNothingWasWrittenOrTheSwitchIsOff(): void {
		$this->audit()->record(self::TOOL, 'alice', new ToolFailure('Not allowed.'));
		$this->audit(false)->record(self::TOOL, 'alice', ToolResult::json(['id' => 7]));
		$this->audit(null)->record(self::TOOL, 'alice', ToolResult::json(['id' => 7]));
		self::assertSame([], $this->events);
	}

	/** A listener or a logger that fails never reaches the caller, and the only warning has no private data. */
	public function testAFailedRecordLeavesOneWarningWithoutPrivateData(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->willReturnCallback(static function (string $message, array $context): void {
			self::assertSame(['app', 'tool', 'exception'], array_keys($context));
			self::assertStringNotContainsString('Secret', $message . json_encode($context));
			throw new \RuntimeException('The log is broken');
		});
		$events = $this->createMock(IEventDispatcher::class);
		$events->expects($this->once())->method('dispatchTyped')->willThrowException(new \RuntimeException('Secret title'));
		$this->audit(true, $events, $logger)->record(self::TOOL, 'alice', ToolResult::json(['id' => 7]));
	}

	/** An unreadable switch is neither on nor off: nothing is recorded, and the log says so once. */
	public function testASwitchThatCannotBeReadRecordsNothingAndLeavesOneWarning(): void {
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueBool')->willThrowException(new \RuntimeException('Secret title'));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with($this->anything(), $this->callback(static fn (array $context): bool =>
			$context['tool'] === 'deck_edit_card' && !str_contains((string)json_encode($context), 'Secret')));
		(new WriteAudit(new WriteAuditSetting($config), new WriteOutcomeReader(), $this->dispatcher(), $logger))->record(self::TOOL, 'alice', ToolResult::json(['id' => 7]));
		self::assertSame([], $this->events);
	}

	/** A waived write leaves two lines, before and after: neither can be taken for the other. */
	public function testAWaiverAndItsWriteReadDifferently(): void {
		(new ConfirmationAudit($this->dispatcher(), $this->createMock(LoggerInterface::class)))->record('alice', 'files_create', '/a.md', 'policy-1');
		$this->audit()->record(['name' => 'files_create', 'module' => 'files'], 'alice', ToolResult::json(['id' => 7]));
		[$before, $after] = $this->lines();
		self::assertStringStartsWith('MCP confirmation waived for alice: ', $before);
		self::assertStringStartsWith('MCP write finished for alice: ', $after);
	}

	/** @param bool|null $enabled state of the switch, or null for an installation that never touched it */
	private function audit(?bool $enabled = true, ?IEventDispatcher $events = null, ?LoggerInterface $logger = null): WriteAudit {
		$setting = new WriteAuditSetting((new InMemoryAppConfig())->worker($this));
		if ($enabled !== null) {
			$setting->setEnabled($enabled);
		}
		if ($logger === null) {
			$logger = $this->createMock(LoggerInterface::class);
			$logger->expects($this->never())->method($this->anything());
		}
		return new WriteAudit($setting, new WriteOutcomeReader(), $events ?? $this->dispatcher(), $logger);
	}

	private function dispatcher(): IEventDispatcher {
		$events = $this->createMock(IEventDispatcher::class);
		$events->method('dispatchTyped')->willReturnCallback(function (Event $event): void {
			self::assertInstanceOf(CriticalActionPerformedEvent::class, $event);
			$this->events[] = $event;
		});
		return $events;
	}

	/** @return list<string> the lines as the Auditing app writes them */
	private function lines(): array {
		return array_map(static fn (CriticalActionPerformedEvent $event): string => vsprintf($event->getLogMessage(), array_values($event->getParameters())), $this->events);
	}
}
