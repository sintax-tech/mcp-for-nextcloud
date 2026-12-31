<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Activity;

use OCA\Mcp\L10n\Translator;
use OCA\Mcp\Mcp\Tools\ToolPresentation;
use OCA\Mcp\Mcp\Tools\ToolTitles;
use OCP\Activity\Exceptions\UnknownActivityException;
use OCP\Activity\IEvent;
use OCP\Activity\IProvider;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;

/** Writes the sentence of an MCP write event in the language of whoever reads it. */
final class WriteActivityProvider implements IProvider {
	/**
	 * @param IFactory $languages translations of the app
	 * @param IURLGenerator $urls icon of the app
	 * @param ActivityEventLink|null $links Native link at read time
	 */
	public function __construct(private IFactory $languages, private IURLGenerator $urls, private ?ActivityEventLink $links = null) {
	}

	/**
	 * @param string $language language of the reader
	 * @param IEvent $event stored event
	 * @param IEvent|null $previousEvent unused: writes are never merged, so each call stays one line
	 * @return IEvent the event with its sentence and icon
	 * @throws UnknownActivityException when the event is not an MCP write
	 */
	public function parse($language, IEvent $event, ?IEvent $previousEvent = null): IEvent {
		$outcome = WriteOutcome::tryFrom($event->getSubject());
		if ($event->getApp() !== WriteActivity::APP || $event->getType() !== WriteActivity::TYPE
			|| $outcome === null || $outcome === WriteOutcome::Nothing) {
			throw new UnknownActivityException();
		}
		$parameters = $event->getSubjectParameters();
		$sentence = Translator::with($this->languages->get(WriteActivity::APP, $language),
			static fn (): string => self::sentence($outcome, $parameters['tool'] ?? null, $parameters['module'] ?? null));
		$link = $outcome === WriteOutcome::Written ? $this->links?->forEvent($event, $parameters) : null;
		if ($link !== null) $event->setLink($link);
		elseif ($event->getLink() !== '') $event->setLink('');
		return $event->setParsedSubject($sentence)
			->setIcon($this->urls->getAbsoluteURL($this->urls->imagePath(WriteActivity::APP, 'app-dark.svg')));
	}

	/**
	 * @param WriteOutcome $outcome stored result
	 * @param mixed $tool stored tool name
	 * @param mixed $module stored module
	 * @return string localized sentence; a generic one when the tool no longer exists
	 */
	private static function sentence(WriteOutcome $outcome, mixed $tool, mixed $module): string {
		$title = is_string($tool) ? ToolTitles::known($tool) : null;
		if ($title === null || !is_string($module)) {
			return $outcome === WriteOutcome::Written
				? Translator::t('You changed something with MCP for Cloud')
				: Translator::t('You tried to change something with MCP for Cloud, but the result is incomplete. Check it.');
		}
		// Most titles already name the app ("Edit Deck card"); the others gain it.
		$app = ToolPresentation::moduleTitle($module);
		$action = str_contains($title, $app) ? $title : $title . ' (' . $app . ')';
		return $outcome === WriteOutcome::Written
			? Translator::t('You used MCP for Cloud: %s', [$action])
			: Translator::t('You used MCP for Cloud: %s, but the result is incomplete. Check it.', [$action]);
	}
}
