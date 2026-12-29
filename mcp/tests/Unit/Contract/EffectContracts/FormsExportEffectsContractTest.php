<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Contract\EffectContracts;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Discovery\CapabilityRegistry;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Forms\Exporting\{ExportSubmissionsFlow, ExportSubmissionsHandler, ExportSubmissionsPreview, ResultsDestination};
use OCA\Mcp\Modules\Forms\FormsModule;
use OCA\Mcp\Modules\Forms\Integration\{NativeResultsExport, ResultsAccess, ResultsSchema, StructureCapabilities, SubmissionReads};
use OCA\Mcp\Modules\Forms\ResultFileAccess;
use OCA\Mcp\Modules\Forms\Tools\ExportSubmissions;
use OCA\Mcp\Platform\FileAccess\{ActorRoot, NewFileDestination};
use OCA\Mcp\Tests\Integration\Compat\LegacyCatalogContract;
use OCA\Mcp\Tests\Unit\Contract\Oracle\{CriticalFlow, EffectsGate, FlowRunner};
use OCP\App\IAppManager;
use OCP\Files\{Folder, IRootFolder};
use OCP\Files\Storage\{ILockingStorage, IStorage};
use OCP\{IUser, IUserSession};
use OCP\Lock\ILockingProvider;
use OCP\Share\IManager;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/** Exercises the real confirmation and protected destination boundary through the MCP protocol. */
final class FormsExportEffectsContractTest extends TestCase {
	/** @return void Preview, stale audience, grants, excluded folder and one guarded write. */
	public function testExportEffects(): void {
		$gate = new EffectsGate($this);
		$target = new ExportDestinationFixture();
		$flow = $this->flow($gate, $target);
		$tool = new ExportSubmissions(new ExportSubmissionsHandler($flow), new ExportSubmissionsPreview($flow));
		self::assertSame('results', LegacyCatalogContract::FORMS_ANALYSIS_TOOLS_1_8_0[$tool::definition()->name]);
		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willReturn($tool);
		$apps = $this->createStub(IAppManager::class);
		$apps->method('getAppVersion')->willReturn('5.5.2');
		$apps->method('isEnabledForAnyone')->willReturn(true);
		$logger = new NullLogger();
		$gate->serve(static fn (): array => [new FormsModule($container)],
			static fn (): CapabilityRegistry => new CapabilityRegistry([new StructureCapabilities($apps, $logger, 35, static fn (): bool => true)], $logger));
		$arguments = static fn (): array => ['form_id' => 5, 'folder' => '/', 'format' => 'csv'];
		$critical = (new CriticalFlow('export-submissions', ExportSubmissionsFlow::TOOL, 'forms', 'results',
			$arguments, static fn (): array => $target->writes))
			->hiding(static function () use ($target): void { $target->visible = false; }, static function () use ($target): void { $target->visible = true; })
			->changing(static function () use ($target): void { $target->audience[] = 'bob'; })
			->confirmingWith(static fn (object $response, array $args): array => $args + ['confirm' => true,
				'confirm_shared' => true, 'plan_state' => $response->result->structuredContent->plan_state]);
		(new FlowRunner($this, $gate, 'forms'))->run($critical);
		self::assertSame([['/forms-5.csv', true, 8]], $target->writes);
		$gate->grant('files', 'create', false);
		self::assertSame('Unknown tool', $gate->call(ExportSubmissionsFlow::TOOL, $arguments())['body']->error->message);
	}

	/** @return void An outgoing share in a personal folder still requires shared confirmation. */
	public function testOutgoingShareRequiresSeparateConfirmation(): void {
		$gate = new EffectsGate($this);
		$target = new ExportDestinationFixture();
		$target->audience[] = 'bob';
		$flow = $this->flow($gate, $target);
		$args = ['form_id' => 5, 'folder' => '/', 'format' => 'csv'];
		$plan = $flow->run($args, 'alice', false);
		self::assertTrue($plan['shared']);
		self::assertSame(['bob'], $plan['audience']['users']);
		$reply = $flow->run($args + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice', true);
		self::assertTrue(json_decode($reply['content'][0]['text'], true)['requiresConfirmation']);
		self::assertSame([], $target->writes);
	}

	/** @return void Personal audiences are capped, while received folders disclose counts only. */
	public function testAudiencePrivacyAndCompleteFingerprint(): void {
		$gate = new EffectsGate($this);
		$target = new ExportDestinationFixture();
		$target->audience = ['alice', ...array_map(static fn (int $n): string => sprintf('recipient-%02d', $n), range(1, 30))];
		$target->mail = ['recipient@example.test'];
		$flow = $this->flow($gate, $target);
		$args = ['form_id' => 5, 'folder' => '/', 'format' => 'csv', 'name' => 'custom.csv'];
		$personal = $flow->run($args, 'alice', false);
		self::assertSame('/custom.csv', $personal['path']);
		self::assertSame(30, $personal['audience']['userCount']);
		self::assertCount(20, $personal['audience']['users']);
		self::assertFalse($personal['audience']['fullyEnumerated']);
		$rendered = \OCA\Mcp\Modules\Forms\Presentation\ExportPlan::render($personal);
		self::assertStringContainsString('and 10 more', $rendered);
		self::assertStringNotContainsString('recipient-21', $rendered);
		self::assertSame(['recipient@example.test'], $personal['audience']['mail']);
		$target->audience[30] = 'recipient-z';
		$changed = $flow->run($args, 'alice', false);
		self::assertSame($personal['audience'], $changed['audience']);
		self::assertNotSame($personal['plan_state'], $changed['plan_state']);

		$target->scope = 'shared';
		$target->owner = 'owner-only';
		$shared = $flow->run($args, 'alice', false);
		self::assertSame('owner-only', $shared['access']['owner']);
		self::assertSame(31, $shared['audience']['userCount'] + $shared['audience']['mailCount']);
		self::assertSame([], $shared['audience']['users']);
		self::assertSame([], $shared['audience']['mail']);
		self::assertStringNotContainsString('recipient-', json_encode($shared, JSON_THROW_ON_ERROR));
		$target->audience[30] = 'recipient-changed';
		$changed = $flow->run($args, 'alice', false);
		self::assertSame($shared['audience'], $changed['audience']);
		self::assertNotSame($shared['plan_state'], $changed['plan_state']);
	}

	/** @return void A custom name cannot move the output to another path or use a conflicting extension. */
	public function testCustomNameCannotEscapeOrChangeType(): void {
		$target = new ExportDestinationFixture();
		$flow = $this->flow(new EffectsGate($this), $target);
		foreach (['../outer.csv', 'inner/file.csv', 'inner\\file.csv', 'file.xlsx'] as $name) {
			try {
				$flow->run(['form_id' => 5, 'folder' => '/', 'format' => 'csv', 'name' => $name], 'alice', false);
				self::fail('Invalid export name was admitted');
			} catch (\OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException $error) {
				self::assertSame('Invalid argument: name', $error->getMessage());
			}
		}
		self::assertSame([], $target->writes);
	}

	/** @return void The export preserves the protected port's uncertain outcome and never retries. */
	public function testUncertainDestinationReceiptIsPreserved(): void {
		$gate = new EffectsGate($this);
		$target = new ExportDestinationFixture();
		$target->uncertain = true;
		$flow = $this->flow($gate, $target);
		$args = ['form_id' => 5, 'folder' => '/', 'format' => 'csv'];
		$plan = $flow->run($args, 'alice', false);
		$reply = $flow->run($args + ['confirm' => true, 'plan_state' => $plan['plan_state']], 'alice', true);
		$receipt = json_decode($reply['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
		self::assertSame(['path' => '/forms-5.csv', 'outcome' => 'uncertain', 'verified' => false,
			'formId' => 5, 'format' => 'csv', 'submissionCount' => 0], $receipt);
		self::assertSame([['/forms-5.csv', false, 8]], $target->writes);
	}

	/**
	 * @param EffectsGate $gate Real policy facade.
	 * @param ExportDestinationFixture $target Controlled Files port and native audience.
	 * @return ExportSubmissionsFlow Real flow with native boundaries replaced by fixture data.
	 */
	private function flow(EffectsGate $gate, ExportDestinationFixture $target): ExportSubmissionsFlow {
		$session = $this->createStub(IUserSession::class);
		$user = $this->createStub(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session->method('getUser')->willReturn($user);
		$root = $this->createStub(IRootFolder::class);
		$folder = $this->createStub(Folder::class);
		$folder->method('getPath')->willReturn('/alice/files');
		$folder->method('getId')->willReturn(8);
		$owner = $this->createStub(IUser::class);
		$owner->method('getUID')->willReturnCallback(static fn (): string => $target->owner);
		$folder->method('getOwner')->willReturn($owner);
		$storage = $this->createMockForIntersectionOfInterfaces([IStorage::class, ILockingStorage::class]);
		$storage->method('instanceOfStorage')->willReturn(true);
		$folder->method('getStorage')->willReturn($storage);
		$root->method('getUserFolder')->willReturn($folder);
		$shares = $this->createStub(IManager::class);
		$shares->method('getAccessList')->willReturnCallback(static fn (): array => [
			'users' => $target->audience, 'mail' => $target->mail, 'public' => false, 'remote' => false]);
		$destination = new ResultsDestination($target, new ActorRoot($root, $session), $shares, $gate->config(),
			$this->createStub(ILockingProvider::class));
		$access = $this->createStub(ResultsAccess::class);
		$access->method('full')->willReturn(['version' => '5.5.2', 'form' => new \stdClass()]);
		$reads = $this->createStub(SubmissionReads::class);
		$container = $this->createStub(ContainerInterface::class);
		$container->method('get')->willReturn(new class {
			public function getSubmissionsData(object $form, string $format): string {
				return "Submission ID,Timestamp\n";
			}
		});
		$native = new NativeResultsExport($container, $reads, new ResultsSchema($reads), $this->createStub(ResultFileAccess::class));
		return new ExportSubmissionsFlow($gate->policy(), $access, $native, $destination, new PlanState($gate->config()));
	}
}

/** Controlled protected creation port with an independent visibility refusal. */
final class ExportDestinationFixture implements NewFileDestination {
	public bool $visible = true;
	public bool $uncertain = false;
	public array $audience = ['alice'];
	public array $mail = [];
	public string $scope = 'personal';
	public string $owner = 'alice';
	public array $writes = [];

	/** {@inheritDoc} */
	public function inspect(string $userId, string $path): array {
		if (!$this->visible) {
			throw new ToolFailure('Resource not found.');
		}
		return ['path' => $path, 'folderId' => 8, 'requiresSharedConfirmation' => $this->scope !== 'personal', 'access' => ['scope' => $this->scope, 'owner' => $this->owner]];
	}

	/** {@inheritDoc} */
	public function create(string $userId, string $path, string $content, bool $shared, int $folderId): array {
		$this->writes[] = [$path, $shared, $folderId];
		if ($this->uncertain) {
			return ['path' => $path, 'outcome' => 'uncertain', 'verified' => false];
		}
		return ['path' => $path, 'size' => strlen($content), 'outcome' => 'saved', 'verified' => true];
	}
}
