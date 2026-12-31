<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Activity;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Access\Policy\{PolicyReadBatch, PolicyUnavailable};
use OCA\Mcp\Mcp\Confirmation\WriteReceiptLinks;
use OCA\Mcp\Mcp\Tools\Discovery\ToolAccess;
use OCA\Mcp\Mcp\Tools\ToolTitles;
use OCP\Activity\IEvent;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/** Link projection for the logged-in reader; an unavailable reference leaves the original sentence intact. */
final class ActivityEventLink {
	private const MAX_EVENTS = 50;
	private int $considered = 0;
	private bool $warned = false;
	private bool $policyUnavailable = false;
	private ?PolicyReadBatch $batch = null;
	/** @var array<string,string|null> Native route or refusal by validated target, within this request. */
	private array $memo = [];

	/**
	 * @param IUserSession $session Authenticated viewer.
	 * @param ActivityReference $references Internal target of the event.
	 * @param GrantPolicy $policy Opens the reader’s scoped policy operation.
	 * @param ToolAccess $access Current read grant, app admission and Guests restrictions.
	 * @param WriteReceiptLinks $routes Existing scoped routes and origin check.
	 * @param FormsActivityLink $forms Form editor route.
	 * @param TablesActivityLink $tables Tables native route.
	 * @param LoggerInterface $logger Reports one sanitized resolver failure per request.
	 */
	public function __construct(private IUserSession $session, private ActivityReference $references, private GrantPolicy $policy, private ToolAccess $access,
		private WriteReceiptLinks $routes, private FormsActivityLink $forms, private TablesActivityLink $tables, private LoggerInterface $logger) {}

	/** @param IEvent $event Stored MCP event. @param array $parameters Internal subject parameters. @return string|null Live native link. */
	public function forEvent(IEvent $event, array $parameters): ?string {
		$tool = $parameters['tool'] ?? null;
		try {
			$token = $parameters[ActivityReference::PARAMETER] ?? null;
			if ($this->policyUnavailable || $this->considered >= self::MAX_EVENTS) return null;
			if (!is_string($token) || !is_string($tool)) return null;
			$actor = $this->session->getUser()?->getUID();
			if ($actor === null || $actor === '' || $actor !== $event->getAuthor() || $actor !== $event->getAffectedUser()) return null;
			if ($this->batch !== null && $this->batch->actor !== $actor) return null;
			$this->considered++;
			$target = $this->references->open($token, $actor, $tool);
			if ($target === null) return null;
			$this->batch ??= new PolicyReadBatch($actor);
			$key = serialize([$target->kind, $target->id, $target->calendar]);
			if (!array_key_exists($key, $this->memo)) {
				$this->memo[$key] = $this->resolve($actor, $target, $this->batch, $tool);
			}
			return $this->memo[$key];
		} catch (\Throwable $error) {
			$this->warn(is_string($tool) ? $tool : '', $error);
			return null;
		}
	}
	/**
	 * @param string $actor Authenticated reader.
	 * @param ActivityTarget $target Opened identity.
	 * @param PolicyReadBatch $batch The reader's policy for this request.
	 * @param string $tool Producer for failure diagnostics.
	 * @return string|null Current native link.
	 */
	private function resolve(string $actor, ActivityTarget $target, PolicyReadBatch $batch, string $tool): ?string {
		try {
			return $this->policy->within($actor, fn (): ?string => $this->url($actor, $target), $batch);
		} catch (\Throwable $error) {
			$this->policyUnavailable = $error instanceof PolicyUnavailable && $batch->snapshot === null;
			$this->warn($tool, $error);
			return null;
		}
	}

	/** @param string $tool Stored tool name. @param \Throwable $error Resolver failure. @return void */
	private function warn(string $tool, \Throwable $error): void {
		if ($this->warned) return;
		$this->warned = true;
		try {
			$this->logger->warning('MCP Activity link could not be resolved: {tool}: {exception}', [
				'app' => 'mcp',
				'tool' => ToolTitles::known($tool) === null ? 'unknown' : $tool,
				'exception' => $error::class,
			]);
		} catch (\Throwable) {
			// Even a failed logger leaves the original sentence readable.
		}
	}

	/** @param string $actor Authenticated reader. @param ActivityTarget $target Opened identity. @return string|null Current native link. */
	private function url(string $actor, ActivityTarget $target): ?string {
		$module = $target->module();
		if (!$this->access->allowed(['module' => $module, 'operation' => 'read'] + ($module === 'files' ? [] : ['app' => $module]), $actor)) {
			return null;
		}
		return $this->routes->sameOrigin(match ($module) {
			'forms' => $this->forms->url($actor, (int)$target->id),
			'tables' => $this->tables->url($actor, $target->kind, (int)$target->id),
			default => $this->routes->fromActivity($target, $actor),
		});
	}
}
