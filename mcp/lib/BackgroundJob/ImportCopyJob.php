<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\BackgroundJob;

use OCA\Mcp\Modules\Tables\Integration\{ImportCopy, TablesServices};
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Removes, every hour, the copies of spreadsheets that an import into Tables left in its app data because the whole process
 * was killed. A copy that is younger than an hour stays, since its import may still run. Registered by the app in
 * appinfo/info.xml. Every import does the same first, so nothing depends on this job.
 */
class ImportCopyJob extends TimedJob {
	public const INTERVAL = 3_600;

	/**
	 * @param ITimeFactory $time clock of the server
	 * @param IAppManager $apps whether Tables is there, enabled or not; asking for its app data would make a folder for it
	 * @param ImportCopy $copies the copies
	 */
	public function __construct(ITimeFactory $time, private IAppManager $apps, private ImportCopy $copies) {
		parent::__construct($time);
		$this->setInterval(self::INTERVAL);
		$this->setTimeSensitivity(self::TIME_SENSITIVE);
	}

	/** @param mixed $argument unused */
	protected function run($argument): void {
		if ($this->apps->getAppVersion(TablesServices::APP_ID) !== '0') {
			$this->copies->sweep();
		}
	}
}
