<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Files\Searching;

/** The full-text search itself failed. Its cause stays on the server; reading the files it found fails with other types. */
final class FullTextSearchFailed extends \RuntimeException {
}
