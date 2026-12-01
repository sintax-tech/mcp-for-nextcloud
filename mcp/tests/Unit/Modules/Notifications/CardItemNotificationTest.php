<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Modules\Notifications;

use OCA\Mcp\Access\Excluding\Cards\{CardAdministrativeRule, CardRuleCodec, CardRuleConfig, CardRuleDocument, CardRuleEnforcement, CardProtections};
use OCA\Mcp\Access\Excluding\CollectionExclusions;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\ResourceScope\DeckObjectScope;
use OCA\Mcp\Modules\Deck\Checking\{BoardScope, DeckObjectBoards};
use OCA\Mcp\Modules\Deck\Integration\ParentBoards;
use OCA\Mcp\Modules\Notifications\Integration\{NotificationsGateway, NotificationsSurface};
use OCA\Mcp\Tests\Unit\Access\Excluding\NoCollectionExclusions;
use OCP\IAppConfig;
use OCP\Notification\{IManager, INotification};
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** A hidden card never consumes the public inbox limit or causes a card-specific count signal. */
final class CardItemNotificationTest extends TestCase {
	/** @param int $size Native inbox length. @param bool $lastVisible Last row is an unprotected card.
	 * @return array{NotificationsGateway,CardNotificationSource} Real scoped object decision and one policy read.
	 */
	private function inbox(int $size, bool $lastVisible): array {
		$raw = (new CardRuleCodec())->encode(new CardRuleDocument([], [new CardAdministrativeRule(str_repeat('a', 32), '70', 1)]));
		$config = $this->createMock(IAppConfig::class); $config->method('hasKey')->willReturn(true);
		$config->expects(self::once())->method('getValueString')->willReturn($raw);
		$cards = new CardRuleEnforcement(new CardRuleConfig($config));
		$collections = new NoCollectionExclusions();
		$policy = $this->createMock(GrantPolicy::class); $policy->method('scopeItems')->willReturn(null);
		$objects = new DeckObjectBoards(new BoardScope($policy, $collections, $cards), $this->createMock(ParentBoards::class));
		$rows = [];
		foreach (range($size, 1) as $id) {
			$n = $this->createMock(INotification::class);
			$n->method('getUser')->willReturn('alice'); $n->method('getApp')->willReturn('deck');
			$n->method('getObjectType')->willReturn('card'); $n->method('getObjectId')->willReturn($lastVisible && $id === 1 ? '71' : '70');
			$n->method('getDateTime')->willReturn(new \DateTimeImmutable('@1800000000'));
			$n->expects(self::never())->method('getSubject'); $n->expects(self::never())->method('getMessage');
			$rows[$id] = $n;
		}
		$source = new CardNotificationSource($rows);
		$c = $this->createMock(ContainerInterface::class);
		$c->method('get')->willReturnCallback(static fn (string $id): object => match ($id) {
			NotificationsSurface::HANDLER => $source, DeckObjectScope::class => $objects,
			CardProtections::class => $cards, CollectionExclusions::class => $collections,
			default => throw new \LogicException($id),
		});
		$filter = $this->createMock(INotification::class);
		$filter->method('setUser')->willReturnSelf(); $filter->method('getUser')->willReturn('alice');
		$filter->method('getDateTime')->willReturn(new \DateTimeImmutable('@0'));
		foreach (['getApp','getObjectType','getObjectId','getSubject','getMessage'] as $m) { $filter->method($m)->willReturn(''); }
		$manager = $this->createMock(IManager::class); $manager->method('createNotification')->willReturn($filter);
		return [new NotificationsGateway($c, $manager, new NotificationsSurface(CardNotificationSource::class)), $source];
	}

	/** @return void The second bounded prefix discovers the item after 200 denied rows with the SAME snapshot. */
	public function testTwoHundredProtectedThenOneAdmittedDoesNotHideTheAdmittedRow(): void {
		[$gateway, $source] = $this->inbox(201, true);
		$page = $gateway->latest('alice', 1);
		self::assertSame([1], array_column($page['items'], 'id'));
		self::assertFalse($page['truncated']);
		self::assertSame([200, 1000], $source->calls);
	}

	/** @return void The ordinary short native prefix costs only the original single call. */
	public function testCommonCaseReadsOnlyOneNativePrefix(): void {
		[$gateway, $source] = $this->inbox(10, true);
		self::assertSame([1], array_column($gateway->latest('alice', 1)['items'], 'id'));
		self::assertSame([200], $source->calls);
	}

	/** @return void At the generic native ceiling completeness stays unknown without naming the protected source. */
	public function testNativeCeilingIsConservativeEvenWhenNothingIsAdmitted(): void {
		[$gateway, $source] = $this->inbox(1001, false);
		self::assertSame(['items' => [], 'truncated' => true], $gateway->latest('alice', 1));
		self::assertSame([200, 1000], $source->calls);
	}

	/** @return void New arrivals stay beyond the original horizon, even when the new row would be readable. */
	public function testArrivalBetweenPrefixesDoesNotChangeTheOriginalHorizon(): void {
		[$gateway, $source] = $this->inbox(201, true);
		$source->change = static fn (array $rows): array => [202 => $rows[1]] + $rows;
		$page = $gateway->latest('alice', 1);
		self::assertSame([1], array_column($page['items'], 'id'));
		self::assertFalse($page['truncated']);
	}

	/** @return void A dismissed prefix row does not make the remaining inbox unavailable. */
	public function testDismissBetweenPrefixesDoesNotInvalidateSurvivingIds(): void {
		[$gateway, $source] = $this->inbox(201, true);
		$source->change = static function (array $rows): array { unset($rows[200]); return $rows; };
		self::assertSame([1], array_column($gateway->latest('alice', 1)['items'], 'id'));
	}

	/** @return void Concurrent changes never excuse a native result whose IDs are reordered. */
	public function testExpandedPrefixStillRejectsReorderedIds(): void {
		[$gateway, $source] = $this->inbox(201, true);
		$source->change = static fn (array $rows): array => [1 => $rows[1]] + $rows;
		$this->expectException(\OCA\Mcp\Access\Policy\PolicyUnavailable::class);
		$gateway->latest('alice', 1);
	}
}
