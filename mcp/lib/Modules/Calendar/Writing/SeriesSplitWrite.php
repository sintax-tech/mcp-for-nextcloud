<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Writing;

use OCA\Mcp\Modules\Calendar\Approval\SeriesSplitContext;
use OCA\Mcp\Modules\Calendar\Failures\CalendarException;
use OCA\Mcp\Modules\Calendar\Locating\StoredEvent;
use OCA\Mcp\Modules\Calendar\Presentation\SeriesSplitReceipt;
use OCA\Mcp\Platform\Dav\Calendar;
use Sabre\VObject\Component\VCalendar;

/** Creates and verifies the new series before one conditional truncation: no retry, compensating DELETE or third write. */
final class SeriesSplitWrite {
	/** @param CalendarDav $dav Official native pipeline, including If-None-Match/If-Match and scheduling plugins. @param SeriesSplitReadback $readback Independent exact-URI evidence. @param SeriesSplitReadmission $admission Current original-object authority before the second PUT. */
	public function __construct(private CalendarDav $dav, private SeriesSplitReadback $readback, private SeriesSplitReadmission $admission) {}

	/** @param Calendar $calendar Collection admitted by the confirmed prepare. @param StoredEvent $before Original complete series and ETag. @param VCalendar $truncated Already prepared old series. @param SeriesSplitContext $split New series and two forecasts from this confirmation. @param array<string, mixed> $arguments Confirmed inputs, including shared acknowledgment. @param string $actor Explicit authenticated actor. @return array<string, mixed> Receipt per attempted write and observed read; only fully verified results succeed. @throws \Throwable Initial actor/grant/scope refusal before the first attempt. */
	public function write(Calendar $calendar, StoredEvent $before, VCalendar $truncated, SeriesSplitContext $split, array $arguments, string $actor): array {
		$this->admission->visible($calendar, $actor);
		$newDocument = clone $split->series; $oldDocument = clone $truncated;
		$uid = (string)$before->master()?->UID;
		$new = ['write' => 'notAttempted', 'readback' => 'notRead', 'uid' => $split->uid, 'uri' => $split->uri];
		$old = ['write' => 'notAttempted', 'readback' => 'notRead', 'uid' => $uid, 'uri' => $before->uri];
		try {
			$response = $this->dav->put($actor, $calendar->uri, $split->uri, $newDocument->serialize(), $split->notify);
			$new['write'] = $this->writeState($response->status, 201);
		} catch (\Throwable $error) { $new['write'] = $this->failureState($error); }
		$hidden = false;
		if (in_array($new['write'], ['accepted', 'uncertain'], true)) {
			[$new, $hidden] = $this->observe($new, $calendar, $newDocument, $split->notify, $actor, array_key_exists('external_guests', $arguments));
		}
		// Reading an uncertain outcome helps investigation but never authorizes another write.
		if ($new['write'] !== 'accepted') { return $this->finish($new['write'], $new, $old, $split, $calendar, $actor, $hidden); }
		if ($new['readback'] !== 'verified') { return $this->finish('partial', $new, $old, $split, $calendar, $actor, $hidden); }
		try { $this->admission->check($calendar, $before, $oldDocument, $split, $arguments, $actor); }
		catch (\Throwable) { return $this->finish('partial', $new, $old, $split, $calendar, $actor, original: $before); }
		try {
			$response = $this->dav->update($actor, $calendar->uri, $before->uri, $before->etag, $oldDocument->serialize(), $split->notify);
			$old['write'] = $this->writeState($response->status, 204);
		} catch (\Throwable $error) { $old['write'] = $this->failureState($error); }
		if (in_array($old['write'], ['accepted', 'uncertain'], true)) {
			[$old, $hidden] = $this->observe($old, $calendar, $oldDocument, $split->notify, $actor, array_key_exists('external_guests', $arguments));
		}
		if ($old['write'] !== 'accepted') {
			return $this->finish($old['write'] === 'uncertain' ? 'uncertain' : 'partial', $new, $old, $split, $calendar, $actor, $hidden);
		}
		return $this->finish($old['readback'] === 'verified' ? 'applied' : 'partial', $new, $old, $split, $calendar, $actor, $hidden);
	}

	/** @param array<string, mixed> $stage Known URI/UID and write state. @param Calendar $calendar Admitted collection. @param VCalendar $proposal Detached proposal for comparison. @param bool $notify Scheduling opt-in. @param string $actor Confirmed actor. @return array{array<string, mixed>, bool} One independent observation; write certainty is never upgraded by a later read. */
	private function observe(array $stage, Calendar $calendar, VCalendar $proposal, bool $notify, string $actor, bool $discloseGuests = false): array {
		$observed = $this->readback->read($calendar, $stage['uri'], $stage['uid'], $proposal, $notify, $actor, $discloseGuests);
		$hidden = ($observed['hidden'] ?? false) === true; unset($observed['hidden']);
		return [array_replace($stage, $observed), $hidden];
	}

	/** @param int $status Actual pipeline status. @param int $expected Status required by this operation. @return string A server failure or unexpected response never proves refusal without effects. */
	private function writeState(int $status, int $expected): string {
		return $status === $expected ? 'accepted' : ($status >= 400 && $status < 500 ? 'rejected' : 'uncertain');
	}

	/** @param \Throwable $error Pipeline refusal or lost response. @return string Domain/native client refusals are definite; transport and server failures remain uncertain. */
	private function failureState(\Throwable $error): string {
		return $error instanceof CalendarException && $error->getCode() < 500 ? 'rejected' : 'uncertain';
	}

	/** @param string $status Aggregate observed outcome. @param array<string, mixed> $new First stage. @param array<string, mixed> $old Second stage. @param SeriesSplitContext $split Confirmed forecasts, not delivered messages. @param Calendar $calendar Prepared collection. @param string $actor Explicit actor. @param bool $hidden A read already withheld details. @param StoredEvent|null $original Failed original-object readmission requires checking current disclosure without its stale ETag. @return array<string, mixed> Current permission can redact references but cannot erase surviving write states. */
	private function finish(string $status, array $new, array $old, SeriesSplitContext $split, Calendar $calendar, string $actor, bool $hidden = false, ?StoredEvent $original = null): array {
		if (!$hidden) {
			try { $this->admission->visible($calendar, $actor, $original, $split); }
			catch (\Throwable) { $hidden = true; }
		}
		return SeriesSplitReceipt::result($status, $new, $old, $split, $hidden);
	}
}
