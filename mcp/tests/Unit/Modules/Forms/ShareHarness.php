<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Forms;

require_once __DIR__ . '/../../Tools/Forms/Editing/EditingFixture.php';

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Forms\FormsModule;
use OCA\Mcp\Modules\Forms\Integration\{ShareAudience, ShareNative, ShareUploads};
use OCA\Mcp\Modules\Forms\Presentation\ShareMessages;
use OCA\Mcp\Modules\Forms\Sharing;
use OCA\Mcp\Modules\Forms\Tools;
use OCP\AppFramework\Http\DataResponse;
use OCP\Share\IShare;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Observable in-memory native boundary for the Forms ACL plan and effect contracts. */
final class ShareHarness extends ShareNative {
	public array $rows = [
		11 => ['id' => 11, 'shareType' => IShare::TYPE_USER, 'shareWith' => 'bob', 'permissions' => ['submit'], 'displayName' => "B\u{202E}ob"],
		12 => ['id' => 12, 'shareType' => IShare::TYPE_GROUP, 'shareWith' => 'staff', 'permissions' => ['submit'], 'displayName' => 'Staff'],
		13 => ['id' => 13, 'shareType' => IShare::TYPE_LINK, 'shareWith' => 'private-test-token', 'permissions' => ['embed', 'submit']],
	];
	public array $access = ['permitAllUsers' => false, 'showToAllUsers' => false];
	public array $calls = [];
	public string $title = "Pro\u{202E}of";
	public bool $allowed = true;
	public bool $audienceAllowed = true;
	public bool $folderAllowed = true;
	public ?bool $uploadShared = null;
	public bool $nativeUploadFails = false;
	/** Whether the form can no longer be opened once the native change was made. */
	public bool $closedAfterWrite = false;
	public bool $archived = false;
	public ?int $fileId = null;
	public bool $unlinkSpreadsheet = false;
	public ?string $audienceDenial = null;

	public function __construct() {}

	/** @return array Native-shaped owner, ACL and access reads. */
	public function open(string $actor, int $id): array {
		if (!$this->allowed || $actor !== 'alice') {
			throw new ToolFailure(ShareMessages::refused());
		}
		$form = new class($id, $this->title, $this->fileId) {
			public function __construct(private int $id, private string $title, private ?int $fileId) {}
			public function getId(): int { return $this->id; }
			public function getTitle(): string { return $this->title; }
			public function getFileId(): ?int { return $this->fileId; }
			public function getLockedBy(): ?string { return null; }
			public function getLockedUntil(): int { return 0; }
		};
		return ['form' => $form, 'archived' => $this->archived, 'shares' => array_values($this->rows), 'access' => $this->access,
			'config' => new \stdClass(), 'get' => static fn () => throw new \LogicException()];
	}

	/** @return DataResponse Write to the synthetic native model and report the analogous response. */
	public function apply(array $state, array $change): DataResponse {
		$this->allowed = !$this->closedAfterWrite;
		if (isset($change['access'])) {
			$this->calls[] = 'instance';
			$this->access = $change['access'];
			return new DataResponse($state['form']->getId());
		}
		$id = $change['before']['id'] ?? 1 + max(array_keys($this->rows));
		$this->calls[] = [$id, $change['after']['permissions'] ?? null];
		if ($change['after'] === null) {
			unset($this->rows[$id]);
		} else {
			$this->rows[$id] = ['id' => $id] + $change['after'];
		}
		if ($this->uploadShared !== null) {
			$this->uploadShared = !$this->nativeUploadFails && in_array('results', $change['after']['permissions'] ?? [], true);
		}
		if ($this->unlinkSpreadsheet) {
			$this->fileId = null;
		}
		return $change['before'] === null ? new DataResponse($this->rows[$id], 201) : new DataResponse($id);
	}

	/** @return Sharing\ShareFlow Real planner with the simulated native collaborators. */
	public function flow(TestCase $test, PlanState $tokens): Sharing\ShareFlow {
		$audience = $test->getMockBuilder(ShareAudience::class)->disableOriginalConstructor()->getMock();
		$audience->method('direct')->willReturnCallback(function (string $actor, string $type, string $id): array {
			if (!$this->audienceAllowed) { throw new ToolFailure($this->audienceDenial ?? ShareMessages::recipient()); }
			return ['label' => $id === 'bob' ? "B\u{202E}ob" : $id, 'members' => []];
		});
		$audience->method('instance')->willReturnCallback(function (): void {
			if (!$this->audienceAllowed) { throw new ToolFailure(ShareMessages::instanceDenied()); }
		});
		$uploads = $test->getMockBuilder(ShareUploads::class)->disableOriginalConstructor()->getMock();
		$uploads->method('inspect')->willReturnCallback(function (array $state, array $recipient, bool $results, bool $readback = false): array {
			$ids = [];
			foreach ($this->rows as $row) {
				if ($row['shareType'] === $recipient['shareType'] && $row['shareWith'] === $recipient['shareWith']
					&& in_array('results', $row['permissions'], true)) {
					$ids[] = (string)$row['id'];
				}
			}
			if ($this->uploadShared === false) {
				$ids = [];
			}
			if ($results && !$readback && $ids === [] && !$this->folderAllowed) {
				throw new ToolFailure(ShareMessages::uploads());
			}
			return ['parent' => $results && !$readback && $ids === [] ? 1 : null,
				'target' => $results ? 2 : null, 'matches' => [2 => $ids]];
		});
		return new Sharing\ShareFlow($this, $audience, $uploads, new Sharing\ShareReadback($uploads), $tokens);
	}

	/** @return FormsModule Real tools served by the MCP effect runner. */
	public function module(TestCase $test, PlanState $tokens): FormsModule {
		$flow = $this->flow($test, $tokens);
		$tools = [
			Tools\ListFormShares::class => new Tools\ListFormShares(new Sharing\ListFormSharesHandler($flow)),
			Tools\ShareForm::class => new Tools\ShareForm(new Sharing\ShareFormHandler($flow), new Sharing\ShareFormPreview($flow)),
			Tools\UpdateFormShare::class => new Tools\UpdateFormShare(new Sharing\UpdateFormShareHandler($flow), new Sharing\UpdateFormSharePreview($flow)),
			Tools\UnshareForm::class => new Tools\UnshareForm(new Sharing\UnshareFormHandler($flow), new Sharing\UnshareFormPreview($flow)),
			Tools\SetFormInstanceAccess::class => new Tools\SetFormInstanceAccess(new Sharing\SetFormInstanceAccessHandler($flow), new Sharing\SetFormInstanceAccessPreview($flow)),
		];
		return new FormsModule(new class($tools) implements ContainerInterface {
			public function __construct(private array $tools) {}
			public function get(string $id): mixed { return $this->tools[$id] ?? throw new \LogicException($id); }
			public function has(string $id): bool { return isset($this->tools[$id]); }
		});
	}
}
