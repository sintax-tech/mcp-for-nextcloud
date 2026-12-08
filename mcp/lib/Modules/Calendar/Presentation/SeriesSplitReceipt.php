<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Calendar\Presentation;

use OCA\Mcp\Mcp\Tools\Schema\SchemaBuilder;
use OCA\Mcp\Modules\Calendar\Approval\SeriesSplitContext;

/** Presents observed stage states and potential forecasts; an incomplete split is never a successful tool result. */
final class SeriesSplitReceipt {
	/** Stateless projection only. */
	private function __construct() {}

	/** @param string $status Applied, partial, rejected or uncertain. @param array<string, mixed> $new First write/read states. @param array<string, mixed> $old Second write/read states. @param SeriesSplitContext $split Context of this confirmed preparation. @param bool $hidden Current admission no longer permits references or details. @return array<string, mixed> No server data, approval reservation or guessed delivery receipt. */
	public static function result(string $status, array $new, array $old, SeriesSplitContext $split, bool $hidden): array {
		if ($hidden) {
			foreach (['uid', 'uri', 'etag', 'guestDisclosure'] as $key) { unset($new[$key], $old[$key]); }
		}
		$message = SeriesSplitReceiptMessages::outcome($status, $new, $old);
		if ($status === 'partial' && isset($new['uid'])) { $message .= ' ' . SeriesSplitReceiptMessages::newSeries($new['uid']); }
		$item = ['splitReceipt' => ['status' => $status, 'newSeries' => $new, 'oldSeries' => $old,
			'automaticRetry' => false, 'detailsOmitted' => $hidden, 'message' => $message]];
		if (!$hidden) {
			$item['split'] = ['from' => $split->cut->value(), 'migrated' => $split->migrated,
				'invitations' => ['newSeries' => $split->newSeriesMessages, 'oldSeries' => $split->oldSeriesMessages,
					'requested' => $split->notify, 'deliveryVerified' => false, 'note' => SeriesSplitReceiptMessages::forecast()]];
		}
		$result = SchemaBuilder::result($item);
		return $status === 'applied' ? $result : $result + ['isError' => true];
	}
}
