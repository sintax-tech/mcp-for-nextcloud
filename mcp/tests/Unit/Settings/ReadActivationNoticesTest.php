<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Settings;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Grants\Migration\GrantFoldGate;
use OCA\Mcp\Access\Guests\GuestRestrictions;
use OCA\Mcp\Access\Policy\GroupSourceClassifier;
use OCA\Mcp\Access\Policy\OptionalAppDefaultReads;
use OCA\Mcp\Access\ResourceScope\Groups\{GroupScopeReader, GroupScopeSource};
use OCA\Mcp\Access\Review\ReviewNoticeStore;
use OCA\Mcp\Db\{GroupGrantsMapper, GroupLifeMapper, GroupResourceScopeMapper, ResourceScopeMapper};
use OCA\Mcp\Settings\Integration\AppReadAvailability;
use OCA\Mcp\Settings\ReadActivationNotices;
use OCA\Mcp\Settings\ReadActivationRecipients;
use OCA\Mcp\Tests\Unit\Access\Grants\MatrixFixture;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCP\App\IAppManager;
use OCP\IGroupManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ReadActivationNoticesTest extends TestCase {
	private MatrixFixture $fixture;
	private ReviewNoticeStore $store;
	private ReadActivationNotices $tracker;
	private ?\Closure $interleave = null;

	protected function setUp(): void {
		$this->fixture = new MatrixFixture($this);
		$this->fixture->addUser('first', 'First', groups: ['g1']);
		$this->fixture->addUser('second', 'Second', groups: ['g2']);
		$this->tracker = $this->tracker();
		$this->store = new ReviewNoticeStore($this->fixture->appConfig->worker($this), $this->fixture->writer());
	}

	public function testFirstAdminVisitAndTheEnableEventRecordTheSameActivationOnce(): void {
		$this->setAudience(['g1']);
		$this->tracker->refresh();
		self::assertSame(['first'], $this->readers());
		$this->tracker->observe('notes');
		self::assertSame(['first'], $this->readers());
	}

	public function testConcurrentExpansionRetriesFromTheBaselineWrittenByTheOtherEvent(): void {
		$otherWorker = $this->tracker();
		$this->tracker->refresh();
		$this->setAudience(['g1', 'g2']);
		$this->interleave = function () use ($otherWorker): void {
			$this->setAudience(['g1']);
			$otherWorker->observe('notes');
			$this->setAudience(['g1', 'g2']);
		};
		$this->tracker->observe('notes');
		self::assertSame(['first', 'second'], $this->readers());
		self::assertSame('["g1","g2"]', $this->fixture->appConfig->stored['mcp']['read_activation_notes']);
	}

	public function testConcurrentContractionInvalidatesTheInFlightExpansionWithoutHidingTheNextOne(): void {
		$otherWorker = $this->tracker();
		$this->setAudience(['g1']);
		$this->tracker->observe('notes');
		$this->store->dismiss(ReadActivationNotices::NOTICE);
		$this->setAudience(['g1', 'g2']);
		$this->interleave = function () use ($otherWorker): void {
			$this->setAudience(['g1']);
			$otherWorker->observe('notes');
		};
		$this->tracker->observe('notes');
		self::assertSame([], $this->readers());
		self::assertSame('["g1"]', $this->fixture->appConfig->stored['mcp']['read_activation_notes']);
		$this->setAudience(['g1', 'g2']);
		$this->tracker->observe('notes');
		self::assertSame(['second'], $this->readers());
	}

	public function testContractionPersistsWithoutReopeningTheNoticeAndLaterExpansionReopensIt(): void {
		$this->setAudience(['g1', 'g2']);
		$this->tracker->observe('notes');
		self::assertSame(['first', 'second'], $this->readers());
		$this->store->dismiss(ReadActivationNotices::NOTICE);

		$this->setAudience(['g1']);
		$this->tracker->observe('notes');
		self::assertSame([], $this->readers());
		self::assertSame('["g1"]', $this->fixture->appConfig->stored['mcp']['read_activation_notes']);
		$this->setAudience(['g1', 'g2']);
		$this->tracker->observe('notes');
		self::assertSame(['second'], $this->readers());
	}

	private function tracker(): ReadActivationNotices {
		$policy = $this->createMock(GrantPolicy::class);
		$policy->method('globalEnabled')->willReturn(true);
		$policy->method('connectedUsers')->willReturn(['first', 'second']);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('getBackends')->willReturn([$this->fixture->backend()]);
		$guests = $this->createMock(GuestRestrictions::class);
		$guests->method('allowsApp')->willReturnCallback(function (): bool {
			$interleave = $this->interleave;
			$this->interleave = null;
			$interleave?->__invoke();
			return true;
		});
		$apps = $this->createMock(IAppManager::class);
		$apps->method('getAlwaysEnabledApps')->willReturn([]);
		$policyConfig = $this->fixture->policyConfig;
		$db = InMemoryConfig::groupDatabase($policyConfig)->connection();
		$classifier = new GroupSourceClassifier($groups);
		$reads = new OptionalAppDefaultReads($policyConfig, new GrantFoldGate($policyConfig),
			new GroupGrantsMapper($db), new GroupLifeMapper($db), $classifier, new ResourceScopeMapper($db),
			new GroupScopeReader(new GroupResourceScopeMapper($db), new GroupScopeSource($groups)));

		$config = $this->fixture->appConfig->worker($this);
		$writer = $this->fixture->writer();
		return new ReadActivationNotices($config, new AppReadAvailability($apps, $config),
			new ReadActivationRecipients($policy, $reads, $this->fixture->userManager(), $classifier, $guests),
			new ReviewNoticeStore($config, $writer), $writer, $this->fixture->state(), new NullLogger());
	}

	/** @param list<string> $groups the group audience persisted by Nextcloud before publishing an event */
	private function setAudience(array $groups): void {
		$this->fixture->appConfig->worker($this)->setValueString('notes', 'enabled', json_encode($groups, JSON_THROW_ON_ERROR));
	}

	/** @return list<string> */
	private function readers(): array {
		return array_column((new ReviewNoticeStore($this->fixture->appConfig->worker($this), $this->fixture->writer()))
			->get(ReadActivationNotices::NOTICE)['items'] ?? [], 'uid');
	}
}
