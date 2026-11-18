<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Calendar;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Modules\Calendar\Composing\DateInput;
use OCA\Mcp\Modules\Calendar\Composing\EventBuilder;
use OCA\Mcp\Modules\Calendar\Composing\RecurrenceInput;
use OCA\Mcp\Modules\Calendar\Composing\RecurrenceWriter;
use OCA\Mcp\Modules\Calendar\Composing\SeriesSample;
use OCA\Mcp\Modules\Calendar\Creation\RecurringSeries;
use OCA\Mcp\Modules\Calendar\Editing\SeriesEdit;
use OCA\Mcp\Modules\Calendar\Editing\StoredRepetition;

/**
 * The real repetition of calendar_create_event and series change of calendar_update_event over a given policy, for the
 * tests that build the drafts by hand.
 * A policy mock left unconfigured answers false to every grant, which is the default of calendar.recurrence.
 */
final class RecurrenceDoubles {
	/** Static helper only; never instantiated. */
	private function __construct() {
	}

	/**
	 * @param GrantPolicy $grants policy the series admission reads
	 * @return RecurringSeries the production repetition over that policy
	 */
	public static function series(GrantPolicy $grants): RecurringSeries {
		return new RecurringSeries($grants, new RecurrenceInput(new DateInput()), new RecurrenceWriter(), new SeriesSample());
	}

	/**
	 * @param GrantPolicy $grants policy the series change admission reads
	 * @return SeriesEdit the production change of a whole series over that policy
	 */
	public static function seriesEdit(GrantPolicy $grants): SeriesEdit {
		return new SeriesEdit($grants, new EventBuilder(), new StoredRepetition(), new RecurrenceInput(new DateInput()), new RecurrenceWriter(), new SeriesSample());
	}
}
