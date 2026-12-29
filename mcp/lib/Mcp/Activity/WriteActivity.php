<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Activity;

use OCA\Mcp\Platform\Compat\AppEnablement;
use OCA\Mcp\Platform\Logging\ExceptionDetails;
use OCP\Activity\IManager;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;

/**
 * Publishes one Activity event per MCP write, to the account that made it and to nobody else.
 *
 * The event stores the tool, its module and whether the result was complete: never a title, a path, an argument or a
 * recipient in public fields. A confirmed target can be kept as a sealed parameter. Publishing comes after the write, so a failure here is logged once and never reaches the caller.
 */
final class WriteActivity {
	/** App and type of the events; the type is stored with every event and must not change. */
	public const APP = 'mcp';
	public const TYPE = 'mcp_write';

	/**
	 * @param WriteActivitySetting $setting administrator's switch
	 * @param WriteOutcomeReader $outcomes reads what a call left behind
	 * @param IManager $activity native Activity manager
	 * @param IAppManager $apps tells whether the Activity app is there to keep the event
	 * @param ITimeFactory $time clock of the event
	 * @param LoggerInterface $logger receives only the tool and the exception class of a failed publication
	 * @param ActivityReference|null $references seals optional target identities
	 */
	public function __construct(
		private WriteActivitySetting $setting,
		private WriteOutcomeReader $outcomes,
		private IManager $activity,
		private IAppManager $apps,
		private ITimeFactory $time,
		private LoggerInterface $logger,
		private ?ActivityReference $references = null,
	) {
	}

	/**
	 * @param array{name:string, module:string, activityTarget?:array|false} $definition definition of the write tool that ran
	 * @param string $userId account that made the call
	 * @param array<string, mixed>|\Throwable $answer its result, or what ended it after it started
	 */
	public function record(array $definition, string $userId, #[\SensitiveParameter] array|\Throwable $answer): void {
		try {
			if (!$this->setting->enabled() || !AppEnablement::forAnyone($this->apps, 'activity')) {
				return;
			}
			$outcome = $answer instanceof \Throwable ? $this->outcomes->failure($answer) : $this->outcomes->result($answer);
			if ($outcome === WriteOutcome::Nothing) {
				return;
			}
			$parameters = ['tool' => $definition['name'], 'module' => $definition['module']];
			if ($outcome === WriteOutcome::Written && is_array($answer) && is_array($definition['activityTarget'] ?? null)) {
				$receipt = WriteOutcomeReader::receipt($answer) ?? [];
				$target = null;
				foreach (($receipt['attemptFailed'] ?? false) === true ? [] : $definition['activityTarget'] as $mapping) {
					$target = ActivityTarget::select($mapping, $receipt);
					if ($target !== null) break;
				}
				if ($target !== null && $this->references !== null) {
					try {
						$parameters[ActivityReference::PARAMETER] = $this->references->seal($target, $userId, $definition['name']);
					} catch (\Throwable) {
						// A missing reference must not prevent publishing the sentence.
					}
				}
			}
			$event = $this->activity->generateEvent();
			$event->setApp(self::APP)
				->setType(self::TYPE)
				->setAuthor($userId)
				->setAffectedUser($userId)
				->setTimestamp($this->time->getTime())
				->setSubject($outcome->value, $parameters)
				->setGenerateNotification(false);
			$this->activity->publish($event);
		} catch (\Throwable $error) {
			try {
				$this->logger->warning('MCP write not published to Activity: {tool}: {exception}', [
					'app' => self::APP, 'tool' => $definition['name'], 'exception' => ExceptionDetails::describe($error),
				]);
			} catch (\Throwable) {
				// Even the logger can fail; the receipt of the write still goes out.
			}
		}
	}
}
