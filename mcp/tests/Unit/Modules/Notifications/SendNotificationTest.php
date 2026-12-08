<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Notifications;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Notifications\Integration\NotificationsSender;
use OCA\Mcp\Modules\Notifications\Integration\NotificationsSurface;
use OCA\Mcp\Modules\Notifications\Sending\SendNotificationEffect;
use OCA\Mcp\Modules\Notifications\Sending\SendNotificationInput;
use OCA\Mcp\Modules\Notifications\Sending\SendNotificationPreview;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** notifications_send: the plan never calls notify, the confirmed send runs once and reads the row back. */
final class SendNotificationTest extends TestCase {
	private const PAYLOAD = ['subject' => 'Batch done', 'message' => '3 items need review', 'link' => 'https://cloud.example/apps/files'];

	/** @return void the input accepts only subject, message, link and the injected confirm */
	public function testInputRejectsUnknownKeysAndBadValues(): void {
		$input = new SendNotificationInput();
		self::assertSame(self::PAYLOAD, $input->parse(self::PAYLOAD + ['confirm' => true]));
		self::assertSame(['subject' => 'Hi', 'message' => '', 'link' => ''], $input->parse(['subject' => 'Hi']));
		foreach ([['subject' => ''], ['subject' => str_repeat('a', 256)], ['subject' => "a\nb"],
			['subject' => 'Hi', 'message' => str_repeat('a', 1001)], ['subject' => 'Hi', 'message' => "a\x00b"],
			['subject' => 'Hi', 'link' => 'ftp://x'], ['subject' => 'Hi', 'link' => 'https://a b'], ['subject' => 'Hi', 'user' => 'bob']] as $case) {
			try {
				$input->parse($case);
				self::fail('Accepted: ' . json_encode($case));
			} catch (\InvalidArgumentException) {
			}
		}
	}

	/** @return void the plan describes the payload and never sends */
	public function testPlanSendsNothing(): void {
		$manager = $this->createMock(IManager::class);
		$manager->expects(self::never())->method('notify');
		$manager->expects(self::never())->method('createNotification');
		$sender = $this->sender($manager, granted: true, sent: []);
		$plan = $sender->plan('alice', self::PAYLOAD);
		self::assertSame('Batch done', $plan['subject']);
		self::assertSame('3 items need review', $plan['message']);
		self::assertSame('https://cloud.example/apps/files', $plan['link']);
		self::assertNotSame('', $plan['warning']);
	}

	/** @return void the confirmed send notifies once and reports the read-back id */
	public function testConfirmedSendNotifiesOnceAndReadsBack(): void {
		$notification = $this->createMock(INotification::class);
		$notification->method('getUser')->willReturn('alice');
		$notification->method('getSubject')->willReturn('Batch done');
		$manager = $this->createMock(IManager::class);
		$manager->expects(self::exactly(2))->method('createNotification')->willReturn($notification);
		$manager->expects(self::once())->method('notify')->with($notification);
		$handler = new class($notification) {
			/** @param INotification $row the stored row */
			public function __construct(private INotification $row) {}
			/** @return array<int,INotification> one stored row keyed by its id */
			public function get(INotification $filter, int $limit = 25): array { return [41 => $this->row]; }
		};
		$sender = $this->sender($manager, granted: true, sent: [$handler]);
		$receipt = $sender->apply('alice', self::PAYLOAD);
		self::assertSame('sent', $receipt['outcome']);
		self::assertSame(41, $receipt['id']);
		self::assertTrue($receipt['verified']);
	}

	/** @return void a failed native send is reported and not retried */
	public function testFailedSendIsReportedUncertainAndNotRetried(): void {
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturn($this->createMock(INotification::class));
		$manager->expects(self::once())->method('notify')->willThrowException(new \RuntimeException('no notifier'));
		$sender = $this->sender($manager, granted: true, sent: []);
		$receipt = $sender->apply('alice', self::PAYLOAD);
		self::assertSame('failed', $receipt['outcome']);
		self::assertNull($receipt['id']);
		self::assertFalse($receipt['verified']);
	}

	/** @return void impersonation and a missing grant refuse the send before any native call */
	public function testImpersonationAndMissingGrantRefuse(): void {
		$manager = $this->createMock(IManager::class);
		$manager->expects(self::never())->method('notify');
		$sender = $this->sender($manager, granted: false, sent: [], impersonating: true);
		try {
			$sender->plan('alice', self::PAYLOAD);
			self::fail('Impersonation accepted');
		} catch (ToolFailure) {
		}
		$sender = $this->sender($manager, granted: false, sent: []);
		try {
			$sender->apply('alice', self::PAYLOAD);
			self::fail('Missing grant accepted');
		} catch (ToolFailure) {
		}
		$off = $this->sender($manager, granted: true, sent: [], supported: false);
		try {
			$off->plan('alice', self::PAYLOAD);
			self::fail('Unsupported surface accepted');
		} catch (PolicyUnavailable) {
		}
	}

	/** @return void the effect wraps the receipt and the preview never writes */
	public function testToolCollaborators(): void {
		$manager = $this->createMock(IManager::class);
		$manager->expects(self::never())->method('notify');
		$input = new SendNotificationInput();
		$preview = new SendNotificationPreview($input, $this->sender($manager, granted: true, sent: []));
		$effect = new SendNotificationEffect($input, $this->sender($manager, granted: true, sent: []));
		$plan = $preview->describe('alice', self::PAYLOAD);
		self::assertSame('Batch done', $plan['subject']);
		$error = $effect->apply('alice', ['subject' => '']);
		self::assertArrayHasKey('isError', $error);
	}

	/**
	 * @param IManager $manager native factory and sender mock
	 * @param bool $granted send grant state
	 * @param list<object> $sent objects the lazy container serves as the native handler
	 * @param bool $impersonating whether the session impersonates
	 * @param bool $supported send signature guard state
	 * @return NotificationsSender the real sender with mocked collaborators
	 */
	private function sender(IManager $manager, bool $granted, array $sent, bool $impersonating = false, bool $supported = true): NotificationsSender {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(static fn (string $class) => $sent[0] ?? null);
		$surface = new NotificationsSurface('OCA\\Notifications\\Handler', $supported ? 'OCP\\Notification\\IManager' : 'OCP\\Notification\\Missing');
		$alice = $this->createMock(IUser::class);
		$alice->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($alice);
		$session->method('getImpersonatingUserID')->willReturn($impersonating ? 'admin' : null);
		$grants = $this->createMock(GrantPolicy::class);
		$grants->method('grantedAny')->willReturn($granted);
		return new NotificationsSender($container, $surface, $session, $grants, $manager);
	}
}
