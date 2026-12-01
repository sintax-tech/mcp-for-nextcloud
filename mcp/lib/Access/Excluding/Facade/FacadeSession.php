<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Access\Excluding\Facade;

use Closure;
use InvalidArgumentException;
use OCA\Mcp\Access\Policy\{PolicyConflict, PolicyUnavailable};
use OCA\Mcp\Db\IdentityKey;
use OCP\{IGroupManager, IUserSession};
use Throwable;

/** Enabled-session admission and uniform facade refusals, without caching identity or administrative rights. */
final class FacadeSession {
	/**
	 * @param IUserSession $session Current native session.
	 * @param IGroupManager $groups Official administrative admission.
	 */
	public function __construct(private IUserSession $session, private IGroupManager $groups) {}

	/**
	 * @param string $actorId Exact expected session owner.
	 * @param Closure(string):array $work Operation admitted before any native or policy read.
	 * @return array Operation result without changing its policy failures.
	 */
	public function personal(string $actorId, Closure $work): array {
		return $this->call($actorId, false, $work);
	}

	/**
	 * @param string|null $adminId Exact acting administrator, or null to derive it from the session for entries().
	 * @param Closure(string):array $work Operation supplied with the admitted session administrator.
	 * @return array Administrative result, never another account's personal view.
	 */
	public function administrative(?string $adminId, Closure $work): array {
		return $this->call($adminId, true, $work);
	}

	/**
	 * @param string $actorId Expected session owner, captured by the command's prepare callback.
	 * @return void
	 * @throws InvalidArgumentException When the session changed or is disabled.
	 * @throws PolicyUnavailable When the native session cannot be read reliably.
	 */
	public function assertPersonal(string $actorId): void {
		$this->call($actorId, false, static fn (): array => []);
	}

	/**
	 * @param string|null $expected Exact owner, or null for the administrative directory read.
	 * @param bool $admin Whether native administrative admission is required.
	 * @param Closure(string):array $work Admitted operation.
	 * @return array Complete result; no exception text from native sources becomes a refusal oracle.
	 */
	private function call(?string $expected, bool $admin, Closure $work): array {
		try {
			$user = $this->session->getUser();
			if ($user === null || !$user->isEnabled()) {
				throw new InvalidArgumentException();
			}
			$actor = $user->getUID();
			IdentityKey::user($actor);
			if (($expected !== null && $expected !== $actor) || ($admin && !$this->groups->isAdmin($actor))) {
				throw new InvalidArgumentException();
			}
			return $work($actor);
		} catch (PolicyUnavailable|PolicyConflict $error) {
			throw $error;
		} catch (InvalidArgumentException) {
			throw new InvalidArgumentException('Item protection unavailable');
		} catch (Throwable) {
			throw new PolicyUnavailable('Item protection unavailable');
		}
	}
}
