<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\Notifications\Integration\NotificationsDelivery;
use OCA\Mcp\Modules\Notifications\Integration\NotificationsSurface;
use OCA\Mcp\Modules\Notifications\NotificationsModule;
use OCA\Mcp\Modules\Notifications\Sending\InstanceLink;
use OCA\Mcp\Modules\Notifications\Sending\SendAdmission;
use OCA\Mcp\Modules\Notifications\Sending\SendNotificationHandler;
use OCA\Mcp\Modules\Notifications\Sending\SendNotificationInput;
use OCA\Mcp\Modules\Notifications\Sending\SendNotificationPreview;
use OCA\Mcp\Modules\Notifications\Tools\SendNotification;
use OCA\Mcp\Tests\Unit\Contract\Oracle\CriticalFlow;
use OCA\Mcp\Tests\Unit\Contract\Oracle\EffectsGate;
use OCA\Mcp\Tests\Unit\Contract\Oracle\FlowRunner;
use OCA\Mcp\Tests\Unit\Modules\Notifications\NotificationsDiscoveryProbe;
use OCA\Mcp\Tests\Unit\Modules\Notifications\SendHandlerStub;
use OCA\Mcp\Tests\Unit\Modules\Notifications\SendInbox;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/** Effect contract of notifications_send: the plan stores nothing, and confirm: true stores one notification for the actor. */
final class NotificationsSendEffectsContractTest extends TestCase {
	private EffectsGate $gate;
	private SendInbox $inbox;

	/** @return void the send behind the real admission, over an in-memory Notifications inbox */
	protected function setUp(): void {
		if (!class_exists(\OC\Notification\Notification::class, false)) {
			require __DIR__ . '/../../../fixtures/notifications-native/35/Notification.php';
			require __DIR__ . '/../../../fixtures/notifications-native/35/Action.php';
		}
		$this->gate = new EffectsGate($this);
		$this->inbox = new SendInbox();
		$this->gate->serve(fn (): array => [$this->module()],
			fn (): CapabilityRegistry => new CapabilityRegistry([new NotificationsDiscoveryProbe()], new NullLogger()));
	}

	/** @return void send one notification to oneself: inert plan, one confirmed stored row, no stored plan token */
	public function testSendingANotificationToOneself(): void {
		$flow = (new CriticalFlow('send', 'notifications_send', 'notifications', 'send',
			['subject' => 'Nightly batch done', 'message' => '3 items need review', 'link' => '/apps/files/'], fn (): array => $this->state()))
			->withoutPlanChanged('notifications_send carries no plan_state: it creates a new notification and reads nothing that can change between plan and confirmation.')
			->withoutVisibility('A notification sent to oneself has no target file or item that a tag or an exclusion could hide.');
		(new FlowRunner($this, $this->gate, 'notifications'))->run($flow);
		self::assertCount(1, $this->inbox->rows);
		self::assertSame(EffectsGate::USER, $this->inbox->rows[1]->getUser());
	}

	/** @return array{rows:list<array{user:string,app:string,subject:array<string,mixed>,message:array<string,mixed>,link:string}>} the stored rows */
	private function state(): array {
		return ['rows' => array_values(array_map(static fn (INotification $row): array => ['user' => $row->getUser(), 'app' => $row->getApp(),
			'subject' => $row->getSubjectParameters(), 'message' => $row->getMessageParameters(), 'link' => $row->getLink()], $this->inbox->rows))];
	}

	/** @return NotificationsModule the catalog wired to the in-memory inbox */
	private function module(): NotificationsModule {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn(EffectsGate::USER);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$session->method('getImpersonatingUserID')->willReturn(null);
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturnCallback(static fn (string $key, mixed $default = '') => $key === 'trusted_domains' ? ['cloud.example.com'] : $default);
		$config->method('getSystemValueString')->willReturnCallback(static fn (string $key, string $default = '') => $key === 'overwrite.cli.url' ? 'https://cloud.example.com' : $default);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('getWebroot')->willReturn('');
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturnCallback(fn (): INotification => new \OC\Notification\Notification(
			$this->createMock(\OCP\RichObjectStrings\IValidator::class), $this->createMock(\OCP\RichObjectStrings\IRichTextFormatter::class)));
		$manager->method('notify')->willReturnCallback(function (INotification $notification): void {
			$this->inbox->dispatches++;
			$this->inbox->store($notification);
		});
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getDateTime')->willReturnCallback(static fn (): \DateTime => new \DateTime('2027-01-15 08:00:00', new \DateTimeZone('UTC')));
		$tool = null;
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(function (string $id) use (&$tool): object {
			return match ($id) {
				SendNotification::class => $tool ?? throw new \LogicException('send tool'),
				NotificationsSurface::HANDLER => new SendHandlerStub($this->inbox),
				default => throw new \LogicException($id),
			};
		});
		$input = new SendNotificationInput(new InstanceLink($config, $urls));
		$admission = new SendAdmission($apps, new NotificationsSurface(SendHandlerStub::class), $session, $this->gate->policy());
		$tool = new SendNotification(new SendNotificationHandler($input, $admission, new NotificationsDelivery($manager, $time, $container)),
			new SendNotificationPreview($input, $admission));
		return new NotificationsModule($container);
	}
}
