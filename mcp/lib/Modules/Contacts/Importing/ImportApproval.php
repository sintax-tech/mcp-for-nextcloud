<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Contacts\Importing;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Confirmation\PlanChanged;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Contacts\Locating\AddressBook;

/**
 * Binds the card a confirmation stores to the card its plan showed.
 *
 * The value covers the text of the card, the address book, the contact it replaces and its ETag. A UID generated for a card
 * that had none goes in front of it, so the confirmed call stores the UID the person saw.
 */
final class ImportApproval {
	/** A plan_state that carries a generated UID. */
	private const CARRIED = '/^([0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12})\.[0-9a-f]{64}$/D';

	/** @param PlanState $states instance-secret HMAC of what the plan showed */
	public function __construct(private PlanState $states) {
	}

	/**
	 * @param array<string, mixed> $arguments validated tool arguments
	 * @return string the UID a card without one receives: the one the plan showed, or a new one
	 */
	public function newUid(array $arguments): string {
		return preg_match(self::CARRIED, (string)($arguments[PlanState::ARGUMENT] ?? ''), $found) === 1 ? $found[1] : UidQuality::generate();
	}

	/**
	 * @param string $userId authenticated user
	 * @param AddressBook $book destination address book
	 * @param ImportedCard $card card to import
	 * @param string|null $uri object URI of the contact it replaces, or null for a new one
	 * @param string|null $etag ETag of the contact it replaces, or null for a new one
	 * @return string value of plan_state for that import
	 */
	public function state(string $userId, AddressBook $book, ImportedCard $card, ?string $uri, ?string $etag): string {
		return ($card->generated ? $card->uid . '.' : '') . $this->states->of('contacts_import_contact', $userId, [
			'addressbook' => $book->id, 'owner' => $book->ownerPrincipal, 'uri' => $uri, 'etag' => $etag, 'vcard' => $card->text,
		]);
	}

	/**
	 * @param array<string, mixed> $plan plan of the state found now
	 * @param array<string, mixed> $arguments validated arguments of the confirmed call
	 * @return void
	 * @throws ArgumentValidationException when plan_state, or the ETag of the contact to replace, is missing
	 * @throws PlanChanged when the call does not repeat the plan; nothing was written
	 */
	public function approve(array $plan, array $arguments): void {
		PlanState::require($arguments);
		if (!PlanState::matches($plan[PlanState::ARGUMENT], $arguments)) {
			$changed = ['message' => Translator::t('The import plan changed. Review the new plan before confirming.')];
			throw new PlanChanged(['warnings' => [$changed, ...($plan['warnings'] ?? [])]] + $plan);
		}
		if ($plan['etag'] !== null && !isset($arguments['etag'])) {
			throw new ArgumentValidationException('Invalid argument: etag', 'etag',
				Translator::t('required to update an existing contact; send the etag of the plan'));
		}
	}
}
