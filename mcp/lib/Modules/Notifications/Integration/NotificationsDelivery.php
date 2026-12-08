<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notifications\Integration;

use DateTimeImmutable;
use DateTimeZone;
use OCA\Mcp\Modules\Notifications\Presentation\SendingMessages;
use OCA\Mcp\Modules\Notifications\Sending\NotificationDraft;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Sends one notification of the app mcp to the actor through the OCP notification manager, then reads it back.
 *
 * The notification carries the plain text as subject and message parameters, rendered by {@see McpNotifier}, and an
 * object id unique to this call, so the read-back through the Notifications app's Handler::get finds exactly this row.
 * Nothing is retried: a failed or unconfirmed send is reported as such.
 */
final class NotificationsDelivery {
	/**
	 * @param IManager $notifications native notification factory and dispatch
	 * @param ITimeFactory $time date of the notification
	 * @param ContainerInterface $container lazy Notifications Handler for the read-back
	 */
	public function __construct(
		private IManager $notifications,
		private ITimeFactory $time,
		private ContainerInterface $container,
	) {
	}

	/**
	 * @param string $actor the only recipient: the authenticated account
	 * @param NotificationDraft $draft validated plain text and link
	 * @return array{outcome:string,id:int|null,subject:string,message:string|null,link:string|null,datetime:string|null,detail:string} receipt
	 */
	public function send(string $actor, NotificationDraft $draft): array {
		$token = bin2hex(random_bytes(16));
		$dispatched = false;
		try {
			$notification = $this->notifications->createNotification();
			$notification->setApp(McpNotifier::APP)
				->setUser($actor)
				->setDateTime($this->time->getDateTime('now', new DateTimeZone('UTC')))
				->setObject(McpNotifier::OBJECT_TYPE, $token)
				->setSubject(McpNotifier::SUBJECT, ['subject' => $draft->subject]);
			if ($draft->message !== null) {
				$notification->setMessage(McpNotifier::SUBJECT, ['message' => $draft->message]);
			}
			if ($draft->link !== null) {
				$notification->setLink($draft->link);
			}
			$this->notifications->notify($notification);
			$dispatched = true;
		} catch (Throwable) {
			// Not retried: the native side may already have stored it, so the read-back decides.
		}
		try {
			$row = $this->readBack($actor, $token);
		} catch (Throwable) {
			return $this->receipt('uncertain', null, null, $draft, SendingMessages::uncertain());
		}
		if ($row !== null) {
			return $this->receipt('sent', $row[0], $row[1], $draft, SendingMessages::sent());
		}
		return $dispatched
			? $this->receipt('uncertain', null, null, $draft, SendingMessages::uncertain())
			: $this->receipt('not_sent', null, null, $draft, SendingMessages::notSent());
	}

	/**
	 * @param string $actor recipient
	 * @param string $token object id of this call
	 * @return array{0:int,1:string}|null native id and UTC datetime of the one stored row, null when none is stored
	 * @throws \RuntimeException when the native answer is not exactly zero or one row of this actor and call
	 */
	private function readBack(string $actor, string $token): ?array {
		$filter = $this->notifications->createNotification();
		$filter->setApp(McpNotifier::APP)->setUser($actor)->setObject(McpNotifier::OBJECT_TYPE, $token);
		$rows = $this->container->get(NotificationsSurface::HANDLER)->get($filter, 2);
		if (!is_array($rows) || count($rows) > 1) {
			throw new \RuntimeException('read-back');
		}
		foreach ($rows as $id => $row) {
			if (!is_int($id) || !$row instanceof INotification || $row->getUser() !== $actor || $row->getApp() !== McpNotifier::APP
				|| $row->getObjectId() !== $token) {
				throw new \RuntimeException('read-back');
			}
			return [$id, DateTimeImmutable::createFromInterface($row->getDateTime())->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM)];
		}
		return null;
	}

	/**
	 * @param string $outcome sent, uncertain or not_sent
	 * @param int|null $id native id when read back
	 * @param string|null $datetime stored date when read back
	 * @param NotificationDraft $draft what was asked
	 * @param string $detail translated sentence
	 * @return array{outcome:string,id:int|null,subject:string,message:string|null,link:string|null,datetime:string|null,detail:string}
	 */
	private function receipt(string $outcome, ?int $id, ?string $datetime, NotificationDraft $draft, string $detail): array {
		return ['outcome' => $outcome, 'id' => $id, 'subject' => $draft->subject, 'message' => $draft->message, 'link' => $draft->link,
			'datetime' => $datetime, 'detail' => $detail];
	}
}
