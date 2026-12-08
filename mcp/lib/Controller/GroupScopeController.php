<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Controller;

use InvalidArgumentException;
use OCA\Mcp\Access\Policy\{MissingRevision, PolicyConflict, PolicyUnavailable, PolicyWriter, ScopeInactive, ScopeItemsInaccessible};
use OCA\Mcp\Access\ResourceScope\Groups\{GroupScope, GroupScopeActivation, GroupScopeNavigation, GroupScopeSource, UnsupportedGroupSource};
use OCA\Mcp\Access\ResourceScope\Identity\ScopeFamilies;
use OCA\Mcp\Db\{GroupResourceScopeMapper, PolicyStateMapper};
use OCA\Mcp\Platform\Numbers\DecimalCounter;
use OCA\Mcp\Settings\GroupScopeRows;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\{IRequest, IUserSession};
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Admin-only, CSRF-protected group scope routes under Nextcloud's defaults. GID and navigation member remain
 * separate identities. Preview has no effects; confirmation repeats admission and uses the existing writer CAS
 * and actor-owned receipt. Undo uses the existing /api/grants/undo route, never a second command engine.
 */
final class GroupScopeController extends Controller {
	/**
	 * @param string $appName Registered app identity.
	 * @param IRequest $request Native admin request.
	 * @param GroupResourceScopeMapper $scopes Separate group store, never a fabricated user scope.
	 * @param GroupScopeNavigation $navigation Existing collection metadata in a validated member's context.
	 * @param GroupScopeSource $source Restriction admission independent of grant trust.
	 * @param GroupScopeRows $rows Existing detached summary presenter.
	 * @param GroupScopeActivation $activation Shipped family barrier.
	 * @param PolicyWriter $writer Shared revision, transaction, receipts and outbox facade.
	 * @param PolicyStateMapper $state Authoritative global revision.
	 * @param IUserSession $session Signed-in administrator established by the framework.
	 * @param LoggerInterface $logger Audit status only, without resource metadata or member context.
	 */
	public function __construct(string $appName, IRequest $request, private GroupResourceScopeMapper $scopes,
		private GroupScopeNavigation $navigation, private GroupScopeSource $source, private GroupScopeRows $rows,
		private GroupScopeActivation $activation, private PolicyWriter $writer, private PolicyStateMapper $state,
		private IUserSession $session, private LoggerInterface $logger) {
		parent::__construct($appName, $request);
	}

	/**
	 * @param string $groupId Exact native group identity.
	 * @return JSONResponse Complete revision-consistent group rows without member enumeration.
	 */
	public function index(string $groupId): JSONResponse {
		return $this->guard('summary', function () use ($groupId): array {
			$this->source->assertWritable($groupId);
			return $this->read(fn (): array => ['subjectType' => 'group', 'groupId' => $groupId,
				'rows' => $this->rows->forGroup($groupId, $this->scopes->forGroup($groupId))]);
		});
	}

	/**
	 * @param string $groupId Exact native group identity.
	 * @param string $module Registered resource family.
	 * @param string $memberUid Explicit navigation member.
	 * @return JSONResponse Saved IDs with metadata visible to the explicitly selected current member only.
	 */
	public function show(string $groupId, string $module, string $memberUid = ''): JSONResponse {
		return $this->guard('show', function () use ($groupId, $module, $memberUid): array {
			ScopeFamilies::for($module);
			return $this->read(function () use ($groupId, $module, $memberUid): array {
				$scope = $this->scopes->forModule($groupId, $module);
				return ['subjectType' => 'group', 'groupId' => $groupId, 'module' => $module,
					'active' => $this->activation->isActive($module), 'mode' => $scope === null ? 'unrestricted' : 'restricted',
					'items' => $this->navigation->describe($groupId, $memberUid, $module, $scope?->items ?? []),
					'limit' => GroupScope::MAX_ITEMS];
			});
		});
	}

	/**
	 * @param string $groupId Exact native group identity.
	 * @param string $module Registered resource family.
	 * @param string $memberUid Explicit navigation member.
	 * @param string $search Bounded collection metadata search.
	 * @param int $page One-based bounded page.
	 * @param string $parent Files parent ID or empty for the member root.
	 * @return JSONResponse Existing bounded collection metadata page, after fresh membership validation.
	 */
	public function candidates(string $groupId, string $module, string $memberUid = '', string $search = '', int $page = 1, string $parent = ''): JSONResponse {
		return $this->guard('candidates', fn (): array => $this->navigation->candidates($groupId, $memberUid, $module,
			$search, $page, $parent === '' ? null : $parent));
	}

	/**
	 * @param string $groupId Exact native group identity.
	 * @param string $module Registered resource family.
	 * @return JSONResponse Read-only proposal; confirmation must repeat all context checks and the revision CAS.
	 */
	public function preview(string $groupId, string $module): JSONResponse {
		return $this->guard('preview', function () use ($groupId, $module): array {
			[$expected, $items] = $this->draft($groupId, $module);
			$result = $this->read(function () use ($groupId, $module, $items): array {
				$current = $this->scopes->forModule($groupId, $module)?->items;
				return ['subjectType' => 'group', 'groupId' => $groupId, 'module' => $module,
					'current' => self::summary($current), 'proposed' => self::summary($items), 'changed' => $current !== $items];
			});
			if ($result['revision'] !== $expected) {
				throw new PolicyConflict();
			}
			return $result;
		});
	}

	/**
	 * @param string $groupId Exact native group identity.
	 * @param string $module Registered resource family.
	 * @return JSONResponse Durable result and shared undo receipt; the navigation UID never reaches the writer.
	 */
	public function update(string $groupId, string $module): JSONResponse {
		return $this->guard('update', function () use ($groupId, $module): array {
			[$expected, $items] = $this->draft($groupId, $module);
			$actor = $this->session->getUser()?->getUID() ?? throw new InvalidArgumentException('Invalid request');
			return $this->writer->setGroupResourceScope($expected, $actor, $groupId, $module, $items);
		});
	}

	/**
	 * @return array{string,?list<string>} Validated revision and canonical proposal, without effects.
	 * @throws MissingRevision Without the revision the administrator read.
	 * @throws PolicyConflict When the policy moved since that read.
	 * @throws InvalidArgumentException For malformed mode, IDs or missing/non-member navigation context.
	 */
	private function draft(string $gid, string $module): array {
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
		if (!$this->activation->isActive($module)) {
			throw new ScopeInactive();
		}
		$mode = $this->request->getParam('mode');
		$raw = $this->request->getParam('items');
		$member = $this->request->getParam('memberUid');
		if (!is_string($member) || !in_array($mode, ['unrestricted', 'restricted'], true)
			|| ($mode === 'unrestricted' ? $raw !== null : !is_array($raw))) {
			throw new InvalidArgumentException('Invalid request');
		}
		$items = $mode === 'unrestricted' ? null : GroupScope::normalize($module, $raw);
		$saved = $this->scopes->forModule($gid, $module)?->items ?? [];
		$added = array_values(array_diff($items ?? [], $saved));
		$inaccessible = $this->navigation->inaccessible($gid, $member, $module, $added);
		if ($inaccessible !== []) {
			throw new ScopeItemsInaccessible($inaccessible);
		}
		return [$expected, $items];
	}

	/**
	 * @param callable():array<string,mixed> $read Complete read performed once, without retries or defaults.
	 * @return array<string,mixed> Data with the revision that enclosed the read.
	 */
	private function read(callable $read): array {
		$revision = $this->state->state()['revision'];
		$result = $read();
		if ($this->state->state()['revision'] !== $revision) {
			throw new PolicyUnavailable('Group scope changed while reading');
		}
		return $result + ['revision' => $revision];
	}

	/**
	 * @param list<string>|null $items Saved or proposed set.
	 * @return array{mode:string,count:?int} Absence and empty restriction remain distinct.
	 */
	private static function summary(?array $items): array {
		return ['mode' => $items === null ? 'unrestricted' : 'restricted', 'count' => $items === null ? null : count($items)];
	}

	/**
	 * @param string $action Fixed operation name, never a resource identifier or display name.
	 * @param callable():array<string,mixed> $work One read or shared writer command.
	 * @return JSONResponse Typed refusal or committed response, with a metadata-free audit status.
	 */
	private function guard(string $action, callable $work): JSONResponse {
		try {
			$response = new JSONResponse($work());
		} catch (MissingRevision) {
			$response = new JSONResponse(['error' => 'PreconditionRequired'], 428);
		} catch (PolicyConflict) {
			$response = new JSONResponse(['error' => 'Conflict'], 409);
		} catch (ScopeInactive) {
			$response = new JSONResponse(['error' => 'ScopeInactive'], 422);
		} catch (ScopeItemsInaccessible $e) {
			$response = new JSONResponse(['error' => 'Inaccessible', 'items' => $e->items], 422);
		} catch (UnsupportedGroupSource) {
			$response = new JSONResponse(['error' => 'UnsupportedGroupSource'], 422);
		} catch (PolicyUnavailable $e) {
			$response = new JSONResponse(['error' => 'Unavailable', 'uncertain' => $e->uncertain], 503);
		} catch (InvalidArgumentException) {
			$response = new JSONResponse(['error' => 'Invalid request'], 400);
		} catch (Throwable) {
			$response = new JSONResponse(['error' => 'Unavailable', 'uncertain' => false], 503);
		}
		try {
			$this->logger->info('MCP group scope admin request', ['app' => 'mcp', 'admin' => $this->session->getUser()?->getUID(),
				'action' => $action, 'status' => $response->getStatus()]);
		} catch (Throwable) {
			// Logging does not change a durable result or expose native collection metadata.
		}
		return $response;
	}
}
