<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Presentation;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanText;
use OCA\Mcp\Modules\Calendar\Composing\InvitableGuestAccounts;
use OCA\Mcp\Modules\Calendar\Approval\PreparedCalendarWrite;
use OCA\Mcp\Modules\Calendar\Locating\StoredEvent;
use Sabre\VObject\Component\VEvent;

/** Classifies admitted event participants using only accounts discoverable by the actor. */
final class GuestDisclosure {
	/** @param GrantPolicy $grants Current actor grants. @param InvitableGuestAccounts $accounts Restricted account search. */
	public function __construct(private GrantPolicy $grants, private InvitableGuestAccounts $accounts) {}

	/** @param string $address Native attendee address. @return bool Whether native sharing search exposes this account in the current actor session. */
	public function visible(string $address): bool {
		return $this->accounts->find((string)preg_replace('/^mailto:/i', '', $address)) !== null;
	}

	/** @param VEvent|null $event Admitted component or native readback. @param string $actor Explicit actor. @param bool $notify Requested sending. @return array<string,mixed> Opt-in participant classification and sending consequences. */
	public function describe(?VEvent $event, string $actor, bool $notify): array {
		if ($event === null || !$this->grants->granted($actor, 'calendar', 'external_guests')) {
			return [];
		}
		$participants = [];
		$external = false;
		foreach ($event->select('ATTENDEE') as $attendee) {
			$email = (string)preg_replace('/^mailto:/i', '', (string)$attendee);
			$account = $this->accounts->find($email);
			$kind = $account === null ? 'external' : 'internal';
			$external = $external || $kind === 'external';
			$participants[] = ['email' => $email, 'kind' => $kind];
		}
		if ($participants === []) {
			return [];
		}
		$message = '';
		if ($external) {
			$message = $notify
				? Translator::t('Nextcloud will attempt to email the external guests outside this server. Delivery is not verified. A sent invitation cannot be recalled; an update or removal may send another email.')
				: Translator::t('External guests will be saved without being notified. No invitation email will be sent for this request.');
		}
		return ['participants' => $participants, 'message' => $message, 'notificationDeliveryVerified' => false];
	}

	/** @param VEvent $event Admitted proposed event. @return list<array<string,string>> Participants for account-only availability and sharing warnings. */
	public function warningGuests(VEvent $event): array {
		$guests = [];
		foreach ($event->select('ATTENDEE') as $property) {
			$email = (string)preg_replace('/^mailto:/i', '', (string)$property);
			$account = $this->accounts->find($email);
			$guests[] = ['uid' => $account?->getUID() ?? $email, 'email' => $email,
				'displayName' => $account?->getDisplayName() ?: $email, 'kind' => $account === null ? 'external' : 'internal'];
		}
		return $guests;
	}

	/** @param PreparedCalendarWrite $prepared Admitted proposal. @param string $actor Explicit actor. @param bool $notify Requested sending. @param bool $disclose Include opt-in participant classification. @param bool $changedGuests Guest arguments are present in a create/update request. @return array<string,mixed> Optional review extension. */
	public function plan(PreparedCalendarWrite $prepared, string $actor, bool $notify, bool $disclose = false, bool $changedGuests = false): array {
		if (!$this->grants->granted($actor, 'calendar', 'external_guests') || !$changedGuests) { return []; }
		$calendar = $prepared->split?->series ?? $prepared->after;
		$event = $prepared->occurrence?->after ?? ($calendar === null ? null : (new StoredEvent(0, '', '', $calendar))->master());
		$disclosure = $disclose ? $this->describe($event, $actor, $notify) : [];
		$result = $disclosure === [] ? [] : ['guestDisclosure' => $disclosure];
		$before = $prepared->occurrence?->before ?? $prepared->before?->master();
		$afterEmails = array_map(static fn ($p): string => strtolower((string)$p), array_values($event?->select('ATTENDEE') ?? []));
		$removed = [];
		foreach ($before?->select('ATTENDEE') ?? [] as $property) {
			$email = (string)preg_replace('/^mailto:/i', '', (string)$property);
			if (!in_array(strtolower((string)$property), $afterEmails, true)) {
				$removed[] = $email;
			}
		}
		if ($removed !== []) { $result['removedGuests'] = $removed; }
		return $result;
	}

	/** @param array<string,mixed> $plan Public plan. @return string Escaped human-readable account/email classification. */
	public static function text(array $plan): string {
		$disclosure = $plan['guestDisclosure'] ?? null;
		$removed = $plan['removedGuests'] ?? [];
		$removal = $removed === [] ? '' : "\n" . Translator::t('- Guests removed: %s', [implode(', ', array_map(PlanText::inline(...), $removed))]);
		if (!is_array($disclosure)) {
			return $removal;
		}
		$rows = [];
		foreach ($disclosure['participants'] as $participant) {
			$label = $participant['kind'] === 'internal' ? Translator::t('internal account') : Translator::t('external email');
			$rows[] = PlanText::inline($participant['email']) . ' (' . $label . ')';
		}
		return $removal . "\n" . Translator::t('- Guest types: %s', [implode('; ', $rows)])
			. ($disclosure['message'] === '' ? '' : "\n" . $disclosure['message']);
	}
}
