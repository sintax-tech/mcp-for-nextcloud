<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Controller;

use InvalidArgumentException;
use OCA\Mcp\Access\Policy\{MissingRevision, PolicyConflict, PolicyUnavailable, PolicyWriter};
use OCA\Mcp\Access\ResourceScope\Groups\GroupScopeOrphans;
use OCA\Mcp\Access\ResourceScope\Identity\ScopeFamilies;
use OCA\Mcp\Db\PolicyStateMapper;
use OCA\Mcp\Platform\Numbers\DecimalCounter;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\{IRequest, IUserSession};
use Throwable;

/** Admin-only and CSRF-protected orphan summaries and removal, under the framework defaults. */
final class GroupScopeOrphansController extends Controller {
	/**
	 * @param string $appName Registered app identity.
	 * @param IRequest $request Native admin request.
	 * @param GroupScopeOrphans $orphans Bounded opaque summaries and fresh existence admission.
	 * @param PolicyWriter $writer Existing policy transaction and receipt facade.
	 * @param PolicyStateMapper $state Authoritative revision.
	 * @param IUserSession $session Signed-in administrator established by Nextcloud.
	 */
	public function __construct(string $appName, IRequest $request, private GroupScopeOrphans $orphans,
		private PolicyWriter $writer, private PolicyStateMapper $state, private IUserSession $session) {
		parent::__construct($appName, $request);
	}

	/**
	 * @param int $page One-based bounded page of stored rules.
	 * @return JSONResponse Opaque missing-GID summaries, pagination and consistent policy revision.
	 */
	public function index(int $page = 1): JSONResponse {
		return $this->guard(function () use ($page): array {
			$revision = $this->state->state()['revision'];
			$result = $this->orphans->page($page);
			if ($this->state->state()['revision'] !== $revision) {
				throw new PolicyUnavailable('Group restrictions changed while reading');
			}
			return $result + ['revision' => $revision];
		});
	}

	/**
	 * @param string $groupId Exact GID supplied in query/body, never a navigation UID.
	 * @param string $module Registered resource family being removed.
	 * @return JSONResponse Existing durable command result and actor-owned undo receipt.
	 */
	public function destroy(string $groupId, string $module): JSONResponse {
		return $this->guard(function () use ($groupId, $module): array {
			ScopeFamilies::for($module);
			$expected = $this->request->getParam('expectedRevision');
			if ($expected === null) {
				throw new MissingRevision();
			}
			if (!is_string($expected)) {
				throw new InvalidArgumentException('Invalid request');
			}
			DecimalCounter::validate($expected);
			if ($this->state->state()['revision'] !== $expected) {
				throw new PolicyConflict();
			}
			$actor = $this->session->getUser()?->getUID() ?? throw new InvalidArgumentException('Invalid request');
			// A list response is not authority. Query the native directory again immediately before the command.
			$this->orphans->requireMissing($groupId);
			return $this->writer->setGroupResourceScope($expected, $actor, $groupId, $module, null);
		});
	}

	/**
	 * @param callable():array<string,mixed> $work One read or one shared command; no external retry.
	 * @return JSONResponse Typed refusal, unavailability or durable result.
	 */
	private function guard(callable $work): JSONResponse {
		try {
			return new JSONResponse($work());
		} catch (MissingRevision) {
			return new JSONResponse(['error' => 'PreconditionRequired'], 428);
		} catch (PolicyConflict) {
			return new JSONResponse(['error' => 'Conflict'], 409);
		} catch (PolicyUnavailable $e) {
			return new JSONResponse(['error' => 'Unavailable', 'uncertain' => $e->uncertain], 503);
		} catch (InvalidArgumentException) {
			return new JSONResponse(['error' => 'Invalid request'], 400);
		} catch (Throwable) {
			return new JSONResponse(['error' => 'Unavailable', 'uncertain' => false], 503);
		}
	}
}
