<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notifications\Integration;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\PolicyUnavailable;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * One native notification for the session's own account, through the server-side notification manager.
 *
 * The plan never calls notify. The confirmed call builds the notification under the app id mcp, sends it once with
 * IManager::notify and reads the stored row back through the native handler. A failed or unverifiable send is
 * reported and never retried.
 */
final class NotificationsSender {
	/** Native app id of every notification this app sends; McpNotifier renders it. */
	public const APP = 'mcp';

	/** @param ContainerInterface $container lazy native handler for the read-back @param NotificationsSurface $surface send signature guard @param IUserSession $session impersonation and signed-in account @param GrantPolicy $grants send grant, re-read on every plan and effect @param IManager $notifications native factory and sender */
	public function __construct(
		private ContainerInterface $container,
		private NotificationsSurface $surface,
		private IUserSession $session,
		private GrantPolicy $grants,
		private IManager $notifications,
	) {
	}

	/**
	 * @param string $actor authenticated account, never an argument
	 * @param array{subject:string,message:string,link:string} $payload validated send payload
	 * @return array{subject:string,message:string,link:string,warning:string} inert plan
	 * @throws PolicyUnavailable when sending is not available on this installation
	 * @throws ToolFailure when impersonation, the signed-in account or the grant refuses the plan
	 */
	public function plan(string $actor, array $payload): array {
		$this->admit($actor);
		return $payload + [
			'warning' => Translator::t('The notification is delivered to your own account and cannot be recalled once sent.'),
		];
	}

	/**
	 * @param string $actor authenticated account, never an argument
	 * @param array{subject:string,message:string,link:string} $payload validated send payload
	 * @return array{outcome:string,id:?int,verified:bool,subject:string,message:string,link:string,note:string} read-back receipt
	 * @throws PolicyUnavailable when sending is not available, or the read-back handler cannot be provided
	 * @throws ToolFailure when impersonation, the signed-in account or the grant refuses the effect
	 */
	public function apply(string $actor, array $payload): array {
		$this->admit($actor);
		$notification = $this->build($actor, $payload);
		$sent = true;
		try {
			$this->notifications->notify($notification);
		} catch (Throwable) {
			$sent = false;
		}
		$id = null;
		$verified = false;
		if ($sent) {
			try {
				$id = $this->readBack($actor, $payload['subject']);
				$verified = $id !== null;
			} catch (Throwable) {
				$id = null;
				$verified = false;
			}
		}
		$outcome = !$sent ? 'failed' : ($verified ? 'sent' : 'uncertain');
		$note = match ($outcome) {
			'sent' => Translator::t('The notification was sent to your own account. A later read shows it with this id.'),
			'failed' => Translator::t('The notification could not be sent. Nothing was stored, and it was not tried again.'),
			default => Translator::t('The notification may have been sent, but the result is uncertain. It was not tried again.'),
		};
		return ['outcome' => $outcome, 'id' => $id, 'verified' => $verified] + $payload + ['note' => $note];
	}

	/**
	 * @param string $actor authenticated account
	 * @throws PolicyUnavailable when the native send shape is missing
	 * @throws ToolFailure when the session is impersonating, is a different account, or lacks the grant
	 */
	private function admit(string $actor): void {
		if ($actor === '' || !$this->surface->sendSupported()) {
			throw new PolicyUnavailable(Translator::t('Sending notifications is not available.'));
		}
		if ($this->session->getImpersonatingUserID() !== null) {
			throw new ToolFailure(Translator::t('Sending a notification while impersonating another account is not allowed.'));
		}
		$user = $this->session->getUser();
		if (!$user instanceof IUser || $user->getUID() !== $actor) {
			throw new ToolFailure(Translator::t('The signed-in account does not match the account that would receive this notification.'));
		}
		if (!$this->grants->grantedAny($actor, 'notifications', ['send'])) {
			throw new ToolFailure(Translator::t('You cannot send notifications.'));
		}
	}

	/**
	 * @param string $actor recipient, always the authenticated account
	 * @param array{subject:string,message:string,link:string} $payload validated send payload
	 * @return INotification the native notification, not yet sent
	 */
	private function build(string $actor, array $payload): INotification {
		$notification = $this->notifications->createNotification();
		$notification->setApp(self::APP);
		$notification->setUser($actor);
		$notification->setDateTime(new DateTimeImmutable('now', new DateTimeZone('UTC')));
		$notification->setSubject($payload['subject']);
		if ($payload['message'] !== '') {
			$notification->setMessage($payload['message']);
		}
		if ($payload['link'] !== '') {
			$notification->setLink($payload['link']);
		}
		return $notification;
	}

	/**
	 * @param string $actor authenticated account
	 * @param string $subject exact subject of the sent notification
	 * @return int|null the stored notification id, or null when no matching own row is found
	 */
	private function readBack(string $actor, string $subject): ?int {
		$handler = $this->container->get(NotificationsSurface::HANDLER);
		if (!is_object($handler)) {
			throw new PolicyUnavailable(Translator::t('Sending notifications is not available.'));
		}
		$filter = $this->notifications->createNotification();
		$filter->setUser($actor);
		$filter->setApp(self::APP);
		$filter->setSubject($subject);
		foreach ($handler->get($filter, 1) as $id => $row) {
			if (is_int($id) && $row instanceof INotification && $row->getUser() === $actor && $row->getSubject() === $subject) {
				return $id;
			}
		}
		return null;
	}
}
