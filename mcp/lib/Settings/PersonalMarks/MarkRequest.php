<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Settings\PersonalMarks;

use DateTimeImmutable;
use InvalidArgumentException;
use OCA\Mcp\Access\Excluding\Events\EventExclusionIdentity;
use OCA\Mcp\Access\Excluding\Events\OccurrenceExclusionIdentity;
use OCA\Mcp\Access\Excluding\Events\PersonalEventQuery;
use OCA\Mcp\Access\Excluding\Events\PersonalEventSelection;
use OCA\Mcp\Access\Excluding\Events\PersonalOccurrenceSelection;
use OCA\Mcp\Access\Excluding\Personal\PersonalCardQuery;
use OCA\Mcp\Access\Excluding\Personal\PersonalMarkTarget;
use OCP\IRequest;

/**
 * Reads the owner's personal mark requests (UI-SC) into the typed values of the contract, before any port is asked.
 * The actor never comes from the request: personal event identities are built for the session owner passed in.
 * Anything malformed is an InvalidArgumentException, which the routes answer as a bad request.
 */
final class MarkRequest {
	/**
	 * @param IRequest $request the current request
	 * @return void No value is returned.
	 */
	public function __construct(private IRequest $request) {}

	/**
	 * @param string $actorId session owner
	 * @return PersonalMarkTarget the item to mark, from kind and its id
	 * @throws InvalidArgumentException for an unknown kind or a malformed id
	 */
	public function target(string $actorId): PersonalMarkTarget {
		return match ($this->text('kind')) {
			PersonalMarkTarget::CARD => PersonalMarkTarget::card($this->text('cardId')),
			PersonalMarkTarget::EVENT => PersonalMarkTarget::event(EventExclusionIdentity::personal($actorId, $this->required('uid')), $this->eventSelection()),
			PersonalMarkTarget::OCCURRENCE => $this->occurrenceTarget($actorId),
			default => throw new InvalidArgumentException('Invalid request'),
		};
	}

	/**
	 * @return string the expected policy revision, a canonical decimal
	 * @throws InvalidArgumentException when it is missing or malformed
	 */
	public function revision(): string {
		$revision = $this->text('expectedRevision');
		if (preg_match('/^(0|[1-9][0-9]{0,18})$/D', $revision) !== 1) {
			throw new InvalidArgumentException('Invalid request');
		}
		return $revision;
	}

	/**
	 * @param string $name parameter holding an opaque id (a receipt)
	 * @return string the id, 1 to 128 printable ASCII bytes
	 * @throws InvalidArgumentException otherwise
	 */
	public function opaque(string $name): string {
		$value = $this->text($name);
		if ($value === '' || strlen($value) > 128 || preg_match('/^[\x21-\x7E]+$/D', $value) !== 1) {
			throw new InvalidArgumentException('Invalid request');
		}
		return $value;
	}

	/**
	 * @throws InvalidArgumentException outside the N5 bounds
	 * @return PersonalCardQuery Result of this operation.
	 */
	public function cardQuery(): PersonalCardQuery {
		$cursor = $this->text('cursor');
		return new PersonalCardQuery($this->text('boardId'), $this->text('q'), $cursor === '' ? null : $cursor);
	}

	/**
	 * @throws InvalidArgumentException outside the N5 bounds or for a malformed date
	 * @return PersonalEventQuery Result of this operation.
	 */
	public function eventQuery(): PersonalEventQuery {
		return new PersonalEventQuery($this->date('from'), $this->date('to'), $this->page('page'), 50, $this->text('q'));
	}

	/**
	 * The exact native selection of one occurrence the owner picked: collection, object, UID, the window it was found in
	 * and its original RID ('date:YYYYMMDD' or 'instant:YYYYMMDDTHHMMSSZ'). The service reopens it natively; this only
	 * refuses a malformed request.
	 *
	 * @throws InvalidArgumentException for a missing part, a malformed RID or a window outside N5
	 * @return PersonalOccurrenceSelection Result of this operation.
	 */
	public function occurrenceSelection(): PersonalOccurrenceSelection {
		return new PersonalOccurrenceSelection($this->eventSelection(), RecurrenceKey::parse($this->required('rid')));
	}

	/**
	 * @return PersonalEventSelection the exact native selection of one event or series: collection, object, UID, window
	 * @throws InvalidArgumentException for a missing part or a window outside N5
	 */
	public function eventSelection(): PersonalEventSelection {
		return new PersonalEventSelection($this->required('calendarUri'), $this->required('objectUri'), $this->required('uid'), $this->eventQuery());
	}

	/**
	 * @throws InvalidArgumentException for a malformed occurrence selection
	 * @param string $actorId Admitted session owner.
	 * @return PersonalMarkTarget Result of this operation.
	 */
	private function occurrenceTarget(string $actorId): PersonalMarkTarget {
		$selection = $this->occurrenceSelection();
		$identity = new OccurrenceExclusionIdentity(EventExclusionIdentity::personal($actorId, $selection->event->uid), $selection->rid);
		return PersonalMarkTarget::occurrence($identity, $selection);
	}

	/**
	 * @param string $name parameter holding a 1-based page
	 * @return int the page, 1 to 10000
	 * @throws InvalidArgumentException otherwise
	 */
	public function page(string $name): int {
		$raw = $this->request->getParam($name, 1);
		$page = is_int($raw) ? $raw : (is_string($raw) && preg_match('/^[1-9][0-9]{0,4}$/D', $raw) === 1 ? (int)$raw : 0);
		if ($page < 1 || $page > 10000) {
			throw new InvalidArgumentException('Invalid request');
		}
		return $page;
	}

	/**
	 * @return string a string parameter, '' when absent; never coerced from arrays
	 * @param string $name Request field name.
	 */
	public function text(string $name): string {
		$value = $this->request->getParam($name, '');
		if (!is_string($value)) {
			throw new InvalidArgumentException('Invalid request');
		}
		return $value;
	}

	/**
	 * @throws InvalidArgumentException when the parameter is empty
	 * @param string $name Request field name.
	 * @return string Result of this operation.
	 */
	private function required(string $name): string {
		$value = $this->text($name);
		if ($value === '') {
			throw new InvalidArgumentException('Invalid request');
		}
		return $value;
	}

	/**
	 * @param string $name Date field, in exact Y-m-d or ISO-8601 DATE_ATOM form.
	 * @return DateTimeImmutable Parsed date without normalization, warnings or trailing bytes.
	 * @throws InvalidArgumentException For malformed, impossible or NUL-containing input, without a private chain.
	 */
	private function date(string $name): DateTimeImmutable {
		$text = $this->text($name);
		foreach (['!Y-m-d', DATE_ATOM] as $format) {
			try { $value = DateTimeImmutable::createFromFormat($format, $text); }
			catch (\ValueError) { throw new InvalidArgumentException('Invalid request'); }
			$errors = DateTimeImmutable::getLastErrors();
			$output = $format === '!Y-m-d' ? 'Y-m-d' : DATE_ATOM;
			$canonical = $format === DATE_ATOM && str_ends_with($text, 'Z') ? substr($text, 0, -1) . '+00:00' : $text;
			if ($value !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
				&& $value->format($output) === $canonical) {
				return $value;
			}
		}
		throw new InvalidArgumentException('Invalid request');
	}
}
