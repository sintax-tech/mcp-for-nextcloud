<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Forms;

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\Results\ToolFailure;
use OCA\Mcp\Modules\Forms\FormsModule;
use OCA\Mcp\Modules\Forms\Integration\{ShareAudience, ShareNative};
use OCA\Mcp\Modules\Forms\Presentation\{LinkMessages, ShareMessages};
use OCA\Mcp\Modules\Forms\Sharing;
use OCA\Mcp\Modules\Forms\Tools;
use OCP\AppFramework\Http\DataResponse;
use OCP\IURLGenerator;
use OCP\Share\IShare;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** A native-shaped public ACL fixture whose credentials are always redacted in effect transcripts. */
final class LinkHarness extends ShareNative {
	public bool $allowed = true;
	public bool $publicAllowed = true;
	public bool $broken = false;
	public string $title = "Public `Survey`";
	public int $expires = 1956528000;
	public int $max = 12;
	public array $rows;
	public array $calls = [];
	public array $tokens = [];

	public function __construct() {
		$this->rows = [
			5 => $this->link(5),
			6 => $this->link(6),
			7 => ['id' => 7, 'shareType' => IShare::TYPE_USER, 'shareWith' => 'bob', 'permissions' => ['submit']],
		];
	}

	/** @return array Native-shaped state with a private credential on each link ACL. */
	public function openLink(string $actor, int $id): array {
		if (!$this->allowed || $actor !== 'alice') {
			throw new ToolFailure(ShareMessages::refused());
		}
		$form = new class($id, $this->title, $this->expires, $this->max) {
			public function __construct(private int $id, private string $title, private int $expires, private int $max) {}
			public function getId(): int { return $this->id; }
			public function getTitle(): string { return $this->title; }
			public function getLockedBy(): ?string { return null; }
			public function getLockedUntil(): int { return 0; }
			public function read(): array { return ['state' => 0, 'opens' => 0, 'expires' => $this->expires, 'maxSubmissions' => $this->max]; }
		};
		$shares = array_filter($this->rows, static fn (array $share): bool => ($share['formId'] ?? 1) === $id);
		return ['form' => $form, 'shares' => array_values($shares), 'archived' => false, 'config' => new \stdClass()];
	}

	/** @return DataResponse Simulated native create or delete. */
	public function applyLink(array $state, ?int $shareId): DataResponse {
		$this->calls[] = $shareId === null ? 'create' : ['revoke', $shareId];
		if ($this->broken) {
			throw new \RuntimeException('private native failure with ' . $this->tokens[5]);
		}
		if ($shareId === null) {
			$id = max(array_keys($this->rows)) + 1;
			$this->rows[$id] = $this->link($id);
			return new DataResponse($this->rows[$id], 201);
		}
		unset($this->rows[$shareId]);
		return new DataResponse($shareId);
	}

	/** @return Sharing\LinkFlow Real authorization flow using the controlled native boundary. */
	public function flow(TestCase $test, PlanState $tokens): Sharing\LinkFlow {
		$audience = $test->getMockBuilder(ShareAudience::class)->disableOriginalConstructor()->getMock();
		$audience->method('publicLink')->willReturnCallback(function (): void {
			if (!$this->publicAllowed) {
				throw new ToolFailure(LinkMessages::disabled());
			}
		});
		$urls = $test->getMockBuilder(IURLGenerator::class)->getMock();
		$urls->method('linkToRouteAbsolute')->willReturnCallback(static fn (string $route, array $args): string =>
			'https://cloud.test/apps/forms/s/' . $args['hash']);
		return new Sharing\LinkFlow($this, $audience, $tokens, $urls);
	}

	/** @return FormsModule Real public link tools for protocol-level tests. */
	public function module(TestCase $test, PlanState $tokens): FormsModule {
		$flow = $this->flow($test, $tokens);
		$tools = [
			Tools\CreateFormLink::class => new Tools\CreateFormLink(new Sharing\CreateFormLinkHandler($flow), new Sharing\CreateFormLinkPreview($flow)),
			Tools\RevokeFormLink::class => new Tools\RevokeFormLink(new Sharing\RevokeFormLinkHandler($flow), new Sharing\RevokeFormLinkPreview($flow)),
		];
		return new FormsModule(new class($tools) implements ContainerInterface {
			public function __construct(private array $tools) {}
			public function get(string $id): mixed { return $this->tools[$id] ?? throw new \LogicException($id); }
			public function has(string $id): bool { return isset($this->tools[$id]); }
		});
	}

	/** @return array<int,int> Observable public share IDs, excluding the credential. */
	public function ids(): array {
		return array_column(array_filter($this->rows, static fn (array $share): bool => $share['shareType'] === IShare::TYPE_LINK), 'id');
	}

	/** @return array Technical native ACL with a synthetic credential of the pinned native length. */
	private function link(int $id): array {
		$token = str_pad('SyntheticBearer', 24 - strlen((string)$id), 'X') . $id;
		$this->tokens[$id] = $token;
		return ['id' => $id, 'shareType' => IShare::TYPE_LINK, 'shareWith' => $token, 'permissions' => ['submit']];
	}
}
