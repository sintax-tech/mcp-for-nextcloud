<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Modules\Notifications\Integration\NotificationsSender;
use OCA\Mcp\Modules\Notifications\Integration\NotificationsSurface;
use OCA\Mcp\Modules\Notifications\NotificationsModule;
use OCA\Mcp\Modules\Notifications\Sending\SendNotificationEffect;
use OCA\Mcp\Modules\Notifications\Sending\SendNotificationInput;
use OCA\Mcp\Modules\Notifications\Sending\SendNotificationPreview;
use OCA\Mcp\Modules\Notifications\Tools\SendNotification;
use OCA\Mcp\Tests\Unit\Contract\Oracle\CriticalFlow;
use OCA\Mcp\Tests\Unit\Contract\Oracle\EffectsGate;
use OCA\Mcp\Tests\Unit\Contract\Oracle\FlowRunner;
use OCA\Mcp\Tests\Unit\Modules\Notifications\NotificationsDiscoveryProbe;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use OCP\RichObjectStrings\IRichTextFormatter;
use OCP\RichObjectStrings\IValidator;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * Effect contract of notifications_send: the preview sends nothing, and confirm: true notifies once through the
 * native manager and stores the row that the read-back reports.
 */
final class NotificationsSendEffectsContractTest extends TestCase {
	private const ID = 41;
	private EffectsGate $gate;
	private IUserSession $session;
	/** @var object{sends:int, rows:array<int,INotification>} */
	private object $outbox;

	/** @return void the send admission behind the real registry */
	protected function setUp(): void {
		$this->gate = new EffectsGate($this);
		$this->loadTypes();
		$outbox = new \stdClass();
		$outbox->sends = 0;
		$outbox->rows = [];
		$this->outbox = $outbox;
		$alice = $this->createMock(IUser::class);
		$alice->method('getUID')->willReturn(EffectsGate::USER);
		$this->session = $this->createMock(IUserSession::class);
		$this->session->method('getUser')->willReturn($alice);
		$this->session->method('getImpersonatingUserID')->willReturn(null);
		$this->gate->serve(fn (): array => [$this->module()],
			fn (): CapabilityRegistry => new CapabilityRegistry([new NotificationsDiscoveryProbe()], new NullLogger()));
	}

	/** @return void send one own notification: inert plan, one native notify and one stored row on confirm */
	public function testSendingOneOwnNotification(): void {
		$flow = (new CriticalFlow('send', 'notifications_send', 'notifications', 'send',
			['subject' => 'Batch done', 'message' => '3 items need review', 'link' => 'https://cloud.example/apps/files'],
			fn (): array => $this->state()))
			->withoutPlanChanged('notifications_send carries no plan_state: the confirmed call re-reads the grant and the session, and every confirmation sends one more notification.')
			->withoutVisibility('A notification is an inbox row, not a file: no system tag or excluded folder can hide it from MCP.');
		(new FlowRunner($this, $this->gate, 'notifications'))->run($flow);
		self::assertSame(1, $this->outbox->sends);
		self::assertSame(['Batch done'], array_values(array_map(static fn (INotification $row): string => $row->getSubject(), $this->outbox->rows)));
	}

	/** @return array{sends:int, stored:list<string>} the native sends and the stored subjects */
	private function state(): array {
		return ['sends' => $this->outbox->sends,
			'stored' => array_map(static fn (INotification $row): string => $row->getSubject(), $this->outbox->rows)];
	}

	/** @return NotificationsModule the catalog wired to the shared outbox */
	private function module(): NotificationsModule {
		$handler = new class($this->outbox) {
			/** @param object{sends:int, rows:array<int,INotification>} $outbox */
			public function __construct(private object $outbox) {
			}

			/** @return array<int,INotification> the stored rows matching the filter, keyed by id */
			public function get(INotification $filter, int $limit = 25): array {
				$rows = [];
				foreach ($this->outbox->rows as $id => $row) {
					if ($row->getUser() === $filter->getUser() && $row->getApp() === $filter->getApp() && $row->getSubject() === $filter->getSubject()) {
						$rows[$id] = $row;
					}
				}
				return array_slice($rows, 0, $limit, true);
			}
		};
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturnCallback(fn (): INotification => new \OC\Notification\Notification(
			$this->createMock(IValidator::class), $this->createMock(IRichTextFormatter::class)));
		$manager->method('notify')->willReturnCallback(function (INotification $notification): void {
			$this->outbox->sends++;
			$this->outbox->rows[self::ID] = $notification;
		});
		$tool = null;
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(function (string $id) use (&$tool, $handler): object {
			if ($id === SendNotification::class) {
				return $tool ?? throw new \LogicException('send tool');
			}
			if ($id === NotificationsSurface::HANDLER) {
				return $handler;
			}
			throw new \LogicException($id);
		});
		$sender = new NotificationsSender($container, new NotificationsSurface(), $this->session, $this->gate->policy(), $manager);
		$input = new SendNotificationInput();
		$tool = new SendNotification(new SendNotificationEffect($input, $sender), new SendNotificationPreview($input, $sender));
		return new NotificationsModule($container);
	}

	/** @return void load the verbatim NC35 types sendSupported reflects */
	private function loadTypes(): void {
		$root = __DIR__ . '/../../../fixtures/notifications-native/35/';
		if (!class_exists(\OC\Notification\Notification::class, false)) {
			require $root . 'Notification.php';
			require $root . 'Action.php';
		}
	}
}
