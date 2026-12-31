<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Forms;

require_once __DIR__ . '/../../Tools/Forms/Editing/EditingFixture.php';

use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Modules\Forms\Creation\UploadFolderPrecheck;
use OCA\Mcp\Modules\Forms\FormsModule;
use OCA\Mcp\Modules\Forms\Integration\CreateNativeThrottle;
use OCA\Mcp\Modules\Forms\Integration\SettingsNativeFactory;
use OCA\Mcp\Modules\Forms\Integration\SettingsState;
use OCA\Mcp\Modules\Forms\Integration\StructureTarget;
use OCA\Mcp\Modules\Forms\Presentation\SettingsPlan;
use OCA\Mcp\Modules\Forms\Settings;
use OCA\Mcp\Modules\Forms\Tools;
use OCA\Mcp\Tests\Unit\Tools\Forms\Editing\EditingForm;
use OCP\AppFramework\Http\DataResponse;
use OCP\Security\Bruteforce\IThrottler;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/** Runs real settings plans and writes with an observable native-shaped fixture. */
final class SettingsHarness {
	public EditingForm $form;
	public array $calls = [];
	public array $permissions = ['edit', 'submit', 'results'];
	public int $responses = 3;
	public int $counts = 0;
	public bool $allowEmail = true;
	public bool $allowPublicLink = true;
	public array $shares = [];
	public ?\Throwable $updateError = null;
	public bool $applyBeforeError = false;
	public bool $readErrorAfterWrite = false;
	public ?object $paths = null;

	public function __construct(public string $version = '5.5.2') {
		$this->form = new class(['state' => 0, 'lockedBy' => null, 'lockedUntil' => 0, 'lastUpdated' => 1]) extends EditingForm {
			public function setTitle(string $title): void { $this->fields['title'] = $title; }

			public function read(): array {
				return $this->fields + ['id' => 1, 'title' => 'Original', 'description' => 'Description', 'ownerId' => $this->getOwnerId(),
					'opens' => 0, 'expires' => 0, 'maxSubmissions' => null, 'confirmationEmailEnabled' => false,
					'confirmationEmailQuestionId' => null, 'confirmationEmailSubject' => null, 'confirmationEmailBody' => null];
			}
		};
	}

	public function getFormIfAllowed(int $id, string $permission): EditingForm {
		if ($this->readErrorAfterWrite && $this->calls !== []) {
			throw new \RuntimeException('Cannot read the native form');
		}
		return $this->form;
	}

	public function isFormArchived(EditingForm $form): bool { return $form->fields['state'] === 2; }
	public function getShares(int $id): array { return $this->shares; }
	public function getPermissions(EditingForm $form): array { return $this->permissions; }
	public function getAllowPublicLink(): bool { return $this->allowPublicLink; }
	public function getQuestion(int $id): array { return ['formId' => 1, 'text' => "Email\u{202E} address"]; }
	public function getAllowConfirmationEmail(): bool { return $this->allowEmail; }
	public function countSubmissions(int $id): int { $this->counts++; return $this->responses; }
	public function validateRecipientQuestionId(EditingForm $form, int $id): void {
		if ($id !== 17) { throw new \InvalidArgumentException('Foreign or incompatible question'); }
	}

	public function updateForm(int $id, array $patch): DataResponse {
		$this->calls[] = [$id, $patch];
		if ($this->updateError !== null && !$this->applyBeforeError) {
			throw $this->updateError;
		}
		$this->form->fields = array_replace($this->form->fields, $patch);
		if ($this->updateError !== null) {
			throw $this->updateError;
		}
		return new DataResponse($id);
	}

	public function flow(TestCase $test, PlanState $tokens, bool $canCount = true): Settings\SettingsFlow {
		$factory = $test->getMockBuilder(SettingsNativeFactory::class)->disableOriginalConstructor()->getMock();
		$factory->method('open')->willReturnCallback(fn () => new Settings\SettingsContext(
			$this->version, $this, $this, $this, $this, $this, $this->paths, $canCount));
		$throttle = new CreateNativeThrottle($test->getMockBuilder(IThrottler::class)->getMock(),
			$test->getMockBuilder(\OCP\IRequest::class)->getMock());
		return new Settings\SettingsFlow($factory, new SettingsState(new StructureTarget(), new UploadFolderPrecheck()),
			new SettingsPlan($tokens), $throttle);
	}

	public function module(TestCase $test, PlanState $tokens): FormsModule {
		$flow = $this->flow($test, $tokens);
		$tools = [
			Tools\ConfigureForm::class => new Tools\ConfigureForm(new Settings\ConfigureFormHandler($flow), new Settings\ConfigureFormPreview($flow)),
			Tools\SetFormState::class => new Tools\SetFormState(new Settings\SetFormStateHandler($flow), new Settings\SetFormStatePreview($flow)),
			Tools\SetConfirmationEmail::class => new Tools\SetConfirmationEmail(new Settings\SetConfirmationEmailHandler($flow), new Settings\SetConfirmationEmailPreview($flow)),
		];
		return new FormsModule(new class($tools) implements ContainerInterface {
			public function __construct(private array $tools) {}
			public function get(string $id): mixed { return $this->tools[$id] ?? throw new \LogicException($id); }
			public function has(string $id): bool { return isset($this->tools[$id]); }
		});
	}

	/** @return array<string,array<string,mixed>> One mutable request per new tool. */
	public static function arguments(): array {
		return [
			Settings\SettingsInput::CONFIGURE => ['form_id' => 1, 'expires' => '2032-01-01T12:30:00+03:00'],
			Settings\SettingsInput::STATE => ['form_id' => 1, 'state' => 'close'],
			Settings\SettingsInput::EMAIL => ['form_id' => 1, 'enabled' => true, 'recipient_question_id' => 17, 'subject' => 'Receipt', 'body' => 'Thanks.'],
		];
	}
}
