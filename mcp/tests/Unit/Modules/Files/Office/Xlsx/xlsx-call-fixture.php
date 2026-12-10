<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

// Child process of XlsxCallMemoryTest: writes the workbook of the shape argv[2] (JSON) to the file argv[1], apart from
// the process that edits it, and prints what was written and the cost of the call over it (JSON).
require __DIR__ . '/../../../../../bootstrap.php';

echo json_encode(\OCA\Mcp\Tests\Unit\Modules\Files\Office\Xlsx\XlsxCallFixture::write($argv[1], json_decode($argv[2], true))), "\n";
