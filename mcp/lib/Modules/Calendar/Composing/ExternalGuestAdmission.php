<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Composing;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\ArgumentGrants;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Calendar\Failures\CalendarArgumentException;
use OCA\Mcp\Modules\Calendar\Presentation\CalendarMessages;
use OCA\Mcp\Modules\Calendar\Scheduling\InvitationSettings;
use OCP\IAppConfig;

/** Admits external addresses while directing discoverable accounts to the released UID argument. */
final class ExternalGuestAdmission {
	/** @param GrantPolicy $grants Current actor grants. @param InvitableGuestAccounts $accounts Restricted account search. @param IAppConfig $config Native iMIP setting. */
	public function __construct(private GrantPolicy $grants, private InvitableGuestAccounts $accounts, private IAppConfig $config) {}

	/** @param string $actor Authenticated UID. @return bool Whether external guest input is permitted. */
	public function allowed(string $actor): bool {
		return $this->grants->granted($actor, 'calendar', 'external_guests');
	}

	/**
	 * @param list<string> $inputs Requested external email addresses.
	 * @param string $actor Organizer UID.
	 * @param bool $notify Whether native invitations were requested.
	 * @param AttendeeResolver $legacy Existing account/organizer admission.
	 * @return list<array{uid:string,email:string,displayName:string,kind:string}> Validated participants.
	 */
	public function resolve(array $inputs, string $actor, bool $notify, AttendeeResolver $legacy): array {
		if (!$this->allowed($actor)) {
			throw new ToolFailure(ArgumentGrants::message('external_guests', 'calendar.external_guests'));
		}
		if (!array_is_list($inputs) || count($inputs) > AttendeeResolver::MAX_ATTENDEES) {
			throw new CalendarArgumentException(CalendarMessages::attendeesInvalid());
		}
		if ($inputs === []) { return []; }
		$organizer = $legacy->organizer($actor);
		$guests = [];
		$seen = [];
		foreach ($inputs as $input) {
			if (!is_string($input)) { throw new CalendarArgumentException(CalendarMessages::attendeesInvalid()); }
			$address = (string)preg_replace('/^mailto:/i', '', $input);
			if (!$this->validEmail($address)) {
				throw new CalendarArgumentException(CalendarMessages::attendeeNotFound($input));
			}
			if ($this->accounts->find($address) !== null) {
				$message = Translator::t('This email belongs to an invitable account. Use attendees with the account ID from users_search.');
				throw new CalendarArgumentException($message, 'external_guests', $message);
			}
			$email = strtolower($address);
			if (isset($seen[$email]) || strcasecmp($email, $organizer['email']) === 0) {
				throw new CalendarArgumentException(CalendarMessages::attendeesInvalid());
			}
			$this->assertSending($notify);
			$seen[$email] = true;
			$guests[] = ['uid' => $email, 'email' => $email, 'displayName' => $email, 'kind' => 'external'];
		}
		return $guests;
	}

	/** @param bool $notify Whether native emails are requested. @return void A changed external partition needs working native iMIP when sending. */
	public function assertSending(bool $notify): void {
		if ($notify && !InvitationSettings::enabled($this->config)) {
			$message = Translator::t('Email invitations are disabled on this server. Enable invitation emails or set send_invitations=false to save external guests without notifying them.');
			throw new CalendarArgumentException($message, 'external_guests', $message);
		}
	}

	/** @param string $address Bare address supplied by the caller. @return bool Strict bounded ASCII email without URI parameters or display-name syntax. */
	private function validEmail(string $address): bool {
		return strlen($address) <= 254
			&& preg_match('/^[\x21-\x7E]+$/D', $address) === 1
			&& filter_var($address, FILTER_VALIDATE_EMAIL) !== false;
	}
}
