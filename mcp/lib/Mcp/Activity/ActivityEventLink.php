<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Activity;

use OCA\Mcp\Mcp\Confirmation\WriteReceiptLinks;
use OCA\Mcp\Mcp\Tools\Discovery\ToolAccess;
use OCP\Activity\IEvent;
use OCP\IUserSession;

/** Link projection for the logged-in reader; an unavailable reference leaves the original sentence intact. */
final class ActivityEventLink {
	/**
	 * @param IUserSession $session Authenticated viewer.
	 * @param ActivityReference $references Internal target of the event.
	 * @param ToolAccess $access Current read grant, app admission and Guests restrictions.
	 * @param WriteReceiptLinks $routes Existing scoped routes and origin check.
	 * @param FormsActivityLink $forms Form editor route.
	 * @param TablesActivityLink $tables Tables native route.
	 */
	public function __construct(private IUserSession $session, private ActivityReference $references, private ToolAccess $access,
		private WriteReceiptLinks $routes, private FormsActivityLink $forms, private TablesActivityLink $tables) {}

	/** @param IEvent $event Stored MCP event. @param array $parameters Internal subject parameters. @return string|null Live native link. */
	public function forEvent(IEvent $event, array $parameters): ?string {
		try {
			$token = $parameters[ActivityReference::PARAMETER] ?? null;
			$tool = $parameters['tool'] ?? null;
			if (!is_string($token) || !is_string($tool)) return null;
			$actor = $this->session->getUser()?->getUID();
			if ($actor === null || $actor === '' || $actor !== $event->getAuthor() || $actor !== $event->getAffectedUser()) return null;
			$target = $this->references->open($token, $actor, $tool);
			if ($target === null) return null;
			$module = $target->module();
			if (!$this->access->allowed(['module' => $module, 'operation' => 'read'] + ($module === 'files' ? [] : ['app' => $module]), $actor)) {
				return null;
			}
			return $this->routes->sameOrigin(match ($module) {
				'forms' => $this->forms->url($actor, (int)$target->id),
				'tables' => $this->tables->url($actor, $target->kind, (int)$target->id),
				default => $this->routes->fromActivity($target, $actor),
			});
		} catch (\Throwable) {
			return null;
		}
	}
}
