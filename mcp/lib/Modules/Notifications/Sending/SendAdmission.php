<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Notifications\Sending;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Notifications\Integration\NotificationsSurface;
use OCA\Mcp\Modules\Notifications\Presentation\SendingMessages;
use OCP\App\IAppManager;
use OCP\IUser;
use OCP\IUserSession;

/**
 * Who may send, decided again on every plan and every effect, before anything is built.
 *
 * The recipient is always the actor of the session. The Notifications app has to be enabled for that account and its
 * native read-back available; an impersonated session, a signed-in account other than the actor and a missing
 * notifications.send grant are refused.
 */
final class SendAdmission {
	/**
	 * @param IAppManager $apps whether the Notifications app is enabled for the actor
	 * @param NotificationsSurface $surface native read-back shape
	 * @param IUserSession $session impersonation and signed-in account
	 * @param GrantPolicy $grants the send grant, re-read on every call
	 */
	public function __construct(
		private IAppManager $apps,
		private NotificationsSurface $surface,
		private IUserSession $session,
		private GrantPolicy $grants,
	) {
	}

	/**
	 * @param string $actor authenticated account, never an argument
	 * @throws ToolFailure when the app is unavailable, the session is impersonating or another account, or the grant is missing
	 */
	public function admit(string $actor): void {
		$user = $this->session->getUser();
		if ($actor === '' || !$user instanceof IUser) {
			throw new ToolFailure(SendingMessages::otherAccount());
		}
		if (!$this->apps->isEnabledForUser('notifications', $user) || !$this->surface->supported()) {
			throw new ToolFailure(SendingMessages::unavailable());
		}
		if ($this->session->getImpersonatingUserID() !== null) {
			throw new ToolFailure(SendingMessages::impersonating());
		}
		if ($user->getUID() !== $actor) {
			throw new ToolFailure(SendingMessages::otherAccount());
		}
		if (!$this->grants->grantedAny($actor, 'notifications', ['send'])) {
			throw new ToolFailure(SendingMessages::notGranted());
		}
	}
}
