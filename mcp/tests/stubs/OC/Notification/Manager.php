<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OC\Notification;

use OCP\Notification\INotification;

/**
 * The core notification manager adds notify() to the OCP manager interface; only that method is declared here,
 * because the signature guard of the app reflects it and the unit tests never send a real notification.
 */
class Manager {
	/**
	 * @param INotification $notification the notification to send
	 * @return void
	 */
	public function notify(INotification $notification): void {
	}
}
