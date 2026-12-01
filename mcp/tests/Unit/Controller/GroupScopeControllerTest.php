<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Controller;

use OCA\Mcp\Access\Policy\{MembershipReader, PolicyConflict, PolicyUnavailable, PolicyWriter};
use OCA\Mcp\Access\ResourceScope\Groups\{GroupScopeActivation, GroupScopeMember, GroupScopeNavigation, GroupScopeSource};
use OCA\Mcp\Access\ResourceScope\NativeResourceEnumerator;
use OCA\Mcp\Controller\GroupScopeController;
use OCA\Mcp\Db\GroupResourceScopeMapper;
use OCA\Mcp\Settings\GroupScopeRows;
use OCA\Mcp\Tests\Unit\Access\ResourceScope\{GroupScopeTestSchema, ScopeFixture};
use OCA\Mcp\Tests\Unit\ArrayGroupBackend;
use OCP\{IGroupManager, IRequest, IUser, IUserManager, IUserSession};
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** Admin group routes retain separate subject identity, revision CAS, fresh membership and explicit confirmation. */
final class GroupScopeControllerTest extends TestCase {
	/** @var ScopeFixture Existing SQLite policy fixture. */
	private ScopeFixture $fx;
	/** @var GroupResourceScopeMapper Separate group storage. */
	private GroupResourceScopeMapper $scopes;
	/** @var list<string> Mutable native membership. */
	private array $members = ['alice'];
	/** @var string Native group source selected by the fixture. */
	private string $sourceName = 'LDAP';
	/** @var NativeResourceEnumerator Existing native metadata source. */
	private NativeResourceEnumerator $resources;
	/** @var PolicyWriter Facade observed only at the write boundary. */
	private PolicyWriter $writer;

	/** @return void Install the additive schema and retain the actual revision/store for all reads. */
	protected function setUp(): void {
		$this->fx = new ScopeFixture($this);
		GroupScopeTestSchema::install($this, $this->fx->database);
		$this->scopes = new GroupResourceScopeMapper($this->fx->db);
		$this->resources = $this->createMock(NativeResourceEnumerator::class);
		$this->writer = $this->createMock(PolicyWriter::class);
	}

	/**
	 * @param array<string,mixed> $params HTTP body parameters.
	 * @return GroupScopeController Actual admission, storage and presenter, with test-only activation.
	 */
	private function controller(array $params = []): GroupScopeController {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $key, mixed $default = null): mixed => $params[$key] ?? $default);
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('getBackends')->willReturn([new ArrayGroupBackend(fn (): array => ['team' => $this->members], $this->sourceName)]);
		$source = new GroupScopeSource($groups);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturnCallback(static fn (string $uid): ?IUser => $uid === 'alice' ? $user : null);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$activation = new GroupScopeActivation(['files' => true, 'calendar' => true]);
		return new GroupScopeController('mcp', $request, $this->scopes,
			new GroupScopeNavigation(new GroupScopeMember($users, new MembershipReader($groups), $source), $this->resources),
			$source, new GroupScopeRows($activation), $activation, $this->writer, $this->fx->state, $session,
			$this->createMock(LoggerInterface::class));
	}

	/** @return void Group rows require no fake user owner or grant trust, including LDAP. */
	public function testSummaryReadsTheGroupStoreWithoutEnumeratingAnyMember(): void {
		$this->resources->expects(self::never())->method('describe');
		$response = $this->controller()->index('team');
		self::assertSame(200, $response->getStatus());
		self::assertSame('team', $response->getData()['groupId']);
		self::assertSame('unrestricted', $response->getData()['rows'][0]['mode']);
		self::assertArrayNotHasKey('uid', $response->getData());
	}

	/** @return void Preview normalizes the proposal and reports counts without changing storage or revision. */
	public function testPreviewHasNoWriterEffectAndConfirmationStoresNoMember(): void {
		$revision = $this->fx->revision();
		$body = ['expectedRevision' => $revision, 'mode' => 'restricted', 'items' => ['42', '42'], 'memberUid' => 'alice'];
		$this->resources->method('inaccessible')->with('alice', 'files', ['42'])->willReturn([]);
		$this->writer->expects(self::once())->method('setGroupResourceScope')->with($revision, 'alice', 'team', 'files', ['42'])
			->willReturn(['revision' => '2', 'changed' => true, 'receiptId' => 'receipt']);
		$controller = $this->controller($body);
		$preview = $controller->preview('team', 'files');
		self::assertSame(200, $preview->getStatus());
		self::assertSame(['mode' => 'restricted', 'count' => 1], $preview->getData()['proposed']);
		self::assertSame($revision, $this->fx->revision());
		self::assertNull($this->scopes->forModule('team', 'files'));
		self::assertSame('receipt', $controller->update('team', 'files')->getData()['receiptId']);
	}

	/** @return void Confirmation revalidates context instead of accepting a prior preview as authority. */
	public function testRemovedMemberCannotConfirmAPreview(): void {
		$controller = $this->controller(['expectedRevision' => $this->fx->revision(), 'mode' => 'restricted', 'items' => [], 'memberUid' => 'alice']);
		$this->resources->method('inaccessible')->willReturn([]);
		$this->writer->expects(self::never())->method('setGroupResourceScope');
		self::assertSame(200, $controller->preview('team', 'files')->getStatus());
		$this->members = [];
		self::assertSame(400, $controller->update('team', 'files')->getStatus());
	}

	/** @return void Missing, stale, inactive and inaccessible proposals never reach the writer. */
	public function testRefusalsDoNotWrite(): void {
		$this->writer->expects(self::never())->method('setGroupResourceScope');
		$this->resources->method('inaccessible')->willReturn(['42']);
		$base = ['mode' => 'restricted', 'items' => ['42'], 'memberUid' => 'alice'];
		self::assertSame(428, $this->controller($base)->preview('team', 'files')->getStatus());
		self::assertSame(409, $this->controller($base + ['expectedRevision' => '999'])->preview('team', 'files')->getStatus());
		self::assertSame(422, $this->controller($base + ['expectedRevision' => $this->fx->revision()])->update('team', 'files')->getStatus());
		self::assertSame('ScopeInactive', $this->controller($base + ['expectedRevision' => $this->fx->revision()])->update('team', 'deck')->getData()['error']);
	}

	/** @return void A concurrent commit is still refused by the transactional writer after the preliminary read. */
	public function testWriterConflictIsReturnedWithoutSuccess(): void {
		$this->resources->method('inaccessible')->willReturn([]);
		$this->writer->method('setGroupResourceScope')->willThrowException(new PolicyConflict());
		$response = $this->controller(['expectedRevision' => $this->fx->revision(), 'mode' => 'unrestricted', 'memberUid' => 'alice'])->update('team', 'files');
		self::assertSame(409, $response->getStatus());
	}

	/** @return void Corrupt group storage cannot be reported as an unrestricted group. */
	public function testStorageFailureIsUnavailable(): void {
		$this->fx->database->dbal->executeStatement('DROP TABLE mcp_group_scope_modes');
		self::assertSame(503, $this->controller()->index('team')->getStatus());
	}
	/** @return void An opaque saved ID can remain while a member adds a collection they can see. */
	public function testAnInvisibleSavedItemDoesNotPreventAddingAVisibleItem(): void {
		$this->fx->db->beginTransaction();
		$this->scopes->replace('team', 'files', ['41'], $this->fx->revision());
		$this->fx->db->commit();
		$revision = $this->fx->revision();
		$this->resources->expects(self::exactly(2))->method('inaccessible')->with('alice', 'files', ['42'])->willReturn([]);
		$this->writer->expects(self::once())->method('setGroupResourceScope')->with($revision, 'alice', 'team', 'files', ['41', '42'])
			->willReturn(['revision' => '2', 'changed' => true, 'receiptId' => 'receipt']);
		$controller = $this->controller(['expectedRevision' => $revision, 'mode' => 'restricted', 'items' => ['41', '42'], 'memberUid' => 'alice']);
		self::assertSame(200, $controller->preview('team', 'files')->getStatus());
		self::assertSame(200, $controller->update('team', 'files')->getStatus());
	}

	/** @return void Newly supplied invisible identities are still refused without any write. */
	public function testANewInvisibleItemIsRefused(): void {
		$this->resources->expects(self::once())->method('inaccessible')->with('alice', 'files', ['42'])->willReturn(['42']);
		$this->writer->expects(self::never())->method('setGroupResourceScope');
		$response = $this->controller(['expectedRevision' => $this->fx->revision(), 'mode' => 'restricted', 'items' => ['42'], 'memberUid' => 'alice'])->update('team', 'files');
		self::assertSame(422, $response->getStatus());
		self::assertSame(['42'], $response->getData()['items']);
	}

	/** @return void A known unsupported source is a stable refusal, independent of transient directory failure. */
	public function testUnsupportedSourceHasATypedRefusal(): void {
		$this->sourceName = 'Guests';
		$response = $this->controller()->index('team');
		self::assertSame(422, $response->getStatus());
		self::assertSame('UnsupportedGroupSource', $response->getData()['error']);
	}

}
