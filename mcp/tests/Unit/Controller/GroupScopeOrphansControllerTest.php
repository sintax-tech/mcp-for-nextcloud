<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Tests\Unit\Controller;

use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\Access\ResourceScope\Groups\{GroupScopeOrphans, GroupScopeSource};
use OCA\Mcp\Controller\GroupScopeOrphansController;
use OCA\Mcp\Db\GroupResourceScopeMapper;
use OCA\Mcp\Tests\Unit\Access\ResourceScope\{GroupScopeTestSchema, ScopeFixture};
use OCA\Mcp\Tests\Unit\ArrayGroupBackend;
use OCP\{IGroupManager, IRequest, IUserSession};
use PHPUnit\Framework\TestCase;

/** Orphan removal uses the existing command and actor-owned receipt and never removes a live group rule. */
final class GroupScopeOrphansControllerTest extends TestCase {
	/** @var ScopeFixture Real policy fixture. */
	private ScopeFixture $fx;
	/** @var PolicyWriter Observed write boundary. */
	private PolicyWriter $writer;
	/** @var array<string,list<string>> Fresh group existence. */
	private array $groups = [];

	/** @return void Install only the packaged additive schema. */
	protected function setUp(): void {
		$this->fx = new ScopeFixture($this);
		GroupScopeTestSchema::install($this, $this->fx->database);
		$this->writer = $this->createMock(PolicyWriter::class);
	}

	/**
	 * @param array<string,mixed> $params HTTP command body.
	 * @return GroupScopeOrphansController Real source admission with the existing policy command boundary.
	 */
	private function controller(array $params = []): GroupScopeOrphansController {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $key, mixed $default = null): mixed => $params[$key] ?? $default);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('getBackends')->willReturn([new ArrayGroupBackend(fn (): array => $this->groups, 'LDAP')]);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($this->fx->user('root'));
		return new GroupScopeOrphansController('mcp', $request,
			new GroupScopeOrphans($this->fx->db, new GroupResourceScopeMapper($this->fx->db), new GroupScopeSource($groups)),
			$this->writer, $this->fx->state, $session);
	}

	/** @return void The memberless command clears exactly one family and returns the shared undo receipt. */
	public function testRemovalUsesTheExistingNullCommandWithoutAMember(): void {
		$revision = $this->fx->revision();
		$this->writer->expects(self::once())->method('setGroupResourceScope')->with($revision, 'root', 'deleted/opaque', 'files', null)
			->willReturn(['revision' => '2', 'changed' => true, 'receiptId' => 'receipt']);
		$response = $this->controller(['expectedRevision' => $revision])->destroy('deleted/opaque', 'files');
		self::assertSame(200, $response->getStatus());
		self::assertSame('receipt', $response->getData()['receiptId']);
	}

	/** @return void A stale orphan list grants no authority after that GID is recreated. */
	public function testALiveGroupCannotUseTheOrphanRemovalRoute(): void {
		$controller = $this->controller(['expectedRevision' => $this->fx->revision()]);
		self::assertSame(200, $controller->index()->getStatus());
		$this->groups['recreated'] = [];
		$this->writer->expects(self::never())->method('setGroupResourceScope');
		self::assertSame(400, $controller->destroy('recreated', 'files')->getStatus());
	}

	/** @return void Revision refusals occur before any command even though no picker or member is involved. */
	public function testMissingAndStaleRevisionsDoNotWrite(): void {
		$this->writer->expects(self::never())->method('setGroupResourceScope');
		self::assertSame(428, $this->controller()->destroy('deleted', 'files')->getStatus());
		self::assertSame(409, $this->controller(['expectedRevision' => '999'])->destroy('deleted', 'files')->getStatus());
	}
}
