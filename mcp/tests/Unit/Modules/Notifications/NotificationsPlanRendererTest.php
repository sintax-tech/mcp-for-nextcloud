<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Notifications;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Notifications\Dismissal\DismissNotificationEffect;
use OCA\Mcp\Modules\Notifications\Dismissal\DismissNotificationInput;
use OCA\Mcp\Modules\Notifications\Dismissal\DismissNotificationPreview;
use OCA\Mcp\Modules\Notifications\Integration\NotificationsDismissal;
use OCA\Mcp\Modules\Notifications\Integration\NotificationsSurface;
use OCA\Mcp\Modules\Notifications\NotificationsModule;
use OCA\Mcp\Modules\Notifications\Presentation\NotificationsSchema;
use OCA\Mcp\Modules\Notifications\Tools\DismissNotification;
use OCA\Mcp\Tests\Unit\Tools\AssertsReadablePlans;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** The readability contract of the one-id dismiss plan and of the send plan. */
final class NotificationsPlanRendererTest extends TestCase {
	use AssertsReadablePlans;

	/** @return void the dismiss plan is text, and text from the notification stays inert */
	public function testEveryWriteHasAReadablePlan(): void {
		$notification = $this->createMock(INotification::class);
		$notification->method('getUser')->willReturn('alice');
		$notification->method('getApp')->willReturn('files_sharing');
		$notification->method('getDateTime')->willReturn(new \DateTime('2027-01-15T08:00:00+00:00'));
		$handler = new class($notification) {
			public int $reads = 0;
			public int $deletes = 0;
			public function __construct(private INotification $notification) {
			}
			public function getById(int $id, string $user): INotification {
				$this->reads++;
				return $this->notification;
			}
			public function deleteById(int $id, string $user, ?INotification $notification = null): bool {
				$this->deletes++;
				return false;
			}
		};
		$handlerClass = $handler::class;
		$root = __DIR__ . '/../../../fixtures/notifications-native/35/';
		if (!class_exists(\OCA\Notifications\Exceptions\NotificationNotFoundException::class, false)) {
			require $root . 'Exceptions/NotificationNotFoundException.php';
		}
		if (!class_exists(\OCA\Notifications\Push::class, false)) {
			require $root . 'Push.php';
		}
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(static function (string $id) use ($handler): object {
			if ($id === NotificationsSurface::PUSH) {
				throw new \RuntimeException('preview pushed');
			}
			return $handler;
		});
		$session = $this->createMock(IUserSession::class);
		$session->method('getImpersonatingUserID')->willReturn(null);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session->method('getUser')->willReturn($user);
		$grants = $this->createMock(GrantPolicy::class);
		$grants->method('grantedAny')->willReturn(true);
		$native = new NotificationsDismissal($container, new NotificationsSurface($handlerClass), $session, $grants);
		$input = new DismissNotificationInput();
		$tool = new DismissNotification(new DismissNotificationEffect($input, $native), new DismissNotificationPreview($input, $native));
		$modules = $this->createMock(ContainerInterface::class);
		$modules->method('get')->willReturn($tool);
		$module = new NotificationsModule($modules);
		$plan = $module->preview('notifications_dismiss', ['id' => 4], 'alice');
		$this->assertEveryWriteToolHasAReadablePlan($module, ['notifications_dismiss' => $plan, 'notifications_send' => $this->sendPlan($session, $grants)]);
		self::assertSame(0, $handler->deletes);
		self::assertSame(1, $handler->reads);
		self::assertSame('dismiss', DismissNotification::definition()->operation);
		self::assertTrue(DismissNotification::definition()->destructiveHint);
		// The reading and dismissal notes, then the note on sending (GU-1).
		$notes = $module->guideNotes();
		self::assertSame([NotificationsSchema::NOTE, NotificationsSchema::DISMISS], array_slice($notes, 0, 2));
		self::assertCount(3, $notes);
		self::assertStringStartsWith('notifications_send sends a native notification only to the authenticated user', $notes[2]);
	}

	/**
	 * @param IUserSession $session alice, not impersonating
	 * @param GrantPolicy $grants every grant
	 * @return array<string,mixed> the plan notifications_send produces for a subject, a message and a link
	 */
	private function sendPlan(IUserSession $session, GrantPolicy $grants): array {
		$config = $this->createMock(\OCP\IConfig::class);
		$config->method('getSystemValue')->willReturn(['cloud.example.com']);
		$config->method('getSystemValueString')->willReturnCallback(static fn (string $key, string $default = ''): string => $key === 'overwrite.cli.url' ? 'https://cloud.example.com' : $default);
		$apps = $this->createMock(\OCP\App\IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$input = new \OCA\Mcp\Modules\Notifications\Sending\SendNotificationInput(new \OCA\Mcp\Modules\Notifications\Sending\InstanceLink($config, $this->createMock(\OCP\IURLGenerator::class)));
		$admission = new \OCA\Mcp\Modules\Notifications\Sending\SendAdmission($apps, new NotificationsSurface(SendHandlerStub::class), $session, $grants);
		$plan = (new \OCA\Mcp\Modules\Notifications\Sending\SendNotificationPreview($input, $admission))
			->describe('alice', ['subject' => 'Batch done', 'message' => 'Three items need review', 'link' => '/apps/files/']);
		self::assertSame('Batch done', $plan['subject']);
		return $plan;
	}
}
