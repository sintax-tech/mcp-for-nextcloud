<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Mail\Tagging;

/** The read-only preview delegate of mail_set_tags. */
final class SetTagsPreview {
	/** @param MailTagSelection $selection Scoped admission. @param MailTagPlan $plans Approval state and presentation. */
	public function __construct(private MailTagSelection $selection, private MailTagPlan $plans) {}
	/** @param array<string,mixed> $arguments Request. @param string $userId Actor. @return array<string,mixed> Plan without effects. */
	public function plan(array $arguments, string $userId): array { return $this->plans->plan($userId, $this->selection->load($arguments, $userId)); }
}
