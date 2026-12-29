<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Tools\Forms\Editing;

require_once __DIR__.'/EditingFixture.php';
require_once dirname(__DIR__, 3).'/Modules/Forms/StructurePlans.php';

use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\Tools\AssertsReadablePlans;
use OCA\Mcp\Modules\Forms\Creation\CreateFormContext;
use OCA\Mcp\Modules\Forms\Creation\CreateFormFlow;
use OCA\Mcp\Modules\Forms\Creation\CreateFormPlan;
use OCA\Mcp\Modules\Forms\Creation\CreateFormRequest;
use OCA\Mcp\Modules\Forms\Creation\CreateFormWriter;
use OCA\Mcp\Modules\Forms\Integration\FormsCreateNativeFactory;
use OCA\Mcp\Modules\Forms\FormsModule;
use OCA\Mcp\Modules\Forms\Creation\CreateFormHandler;
use OCA\Mcp\Modules\Forms\Reading\ListFormsHandler;
use OCA\Mcp\Modules\Forms\Reading\ReadFormHandler;
use OCA\Mcp\Modules\Forms\Reading\ListSubmissionsHandler;
use OCA\Mcp\Modules\Forms\Reading\ReadSubmissionHandler;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Modules\Forms\Editing\EditFlow;
use OCA\Mcp\Modules\Forms\Integration\EditNativeFactory;
use OCA\Mcp\Modules\Forms\Integration\EditState;
use OCA\Mcp\Modules\Forms\Editing\EditPlan;
use OCA\Mcp\Modules\Forms\Editing\EditWriter;
use OCA\Mcp\Modules\Forms\Editing\EditQuestionHandler;
use OCA\Mcp\Modules\Forms\Editing\EditOptionHandler;
use PHPUnit\Framework\TestCase;
use OCA\Mcp\Tests\Unit\Modules\Forms\SettingsHarness;
use OCA\Mcp\Tests\Unit\Modules\Forms\ShareHarness;
use OCA\Mcp\Modules\Forms\Sharing\ShareFlow;
use OCA\Mcp\Modules\Forms\Sharing\LinkFlow;
use OCA\Mcp\Tests\Unit\Modules\Forms\LinkHarness;

require_once __DIR__ . '/../../../Modules/Forms/SettingsHarness.php';
require_once __DIR__ . '/../../../Modules/Forms/ShareHarness.php';
require_once __DIR__ . '/../../../Modules/Forms/LinkHarness.php';
require_once __DIR__ . '/../../../Modules/Forms/CloneHarness.php';

/** Exercises the actual module's preview and renderer through the common readability contract. */
final class AllFormsPlanContract extends TestCase {
	use AssertsReadablePlans;
	/** Covers every write, full option text, hostile fields and the constant native-effects warning.
	 * @return void
	 */
	public function check(): void {
		// No domain data is fetched in the unit renderer context; this service validates inert settings only.
		$native = new class {
			/** Admits the isolated settings fixture.
			 * @param array $settings Supported settings.
			 * @param string $type Supported type.
			 * @return bool Validation result.
			 */
			public function areExtraSettingsValid(array $settings, string $type): bool { return true; }
		};
		$context = new CreateFormContext('5.4.1', $native, $native, $native, $native, $native, $native, $native);
		$factory = $this->createMock(FormsCreateNativeFactory::class); $factory->method('open')->willReturn($context);
		$writer = $this->createMock(CreateFormWriter::class); $writer->expects(self::never())->method('write');
		$flow = new CreateFormFlow($factory, new CreateFormPlan(new PlanState((new InMemoryConfig())->mock($this))), $writer);
		$fixture = new EditingFixture();
		$editFactory = $this->createMock(EditNativeFactory::class); $editFactory->method('open')->willReturn($fixture->context());
		$editWriter = $this->createMock(EditWriter::class); $editWriter->expects(self::never())->method('write');
		$edits = new EditFlow($editFactory, new EditState(), new EditPlan(new PlanState((new InMemoryConfig())->mock($this))), $editWriter);
		$module = \OCA\Mcp\Tests\Unit\Tools\Forms\FormsTestModule::build((new \ReflectionClass(ListFormsHandler::class))->newInstanceWithoutConstructor(), (new \ReflectionClass(ReadFormHandler::class))->newInstanceWithoutConstructor(), (new \ReflectionClass(ListSubmissionsHandler::class))->newInstanceWithoutConstructor(), (new \ReflectionClass(ReadSubmissionHandler::class))->newInstanceWithoutConstructor(), new CreateFormHandler($flow), new EditQuestionHandler($edits), new EditOptionHandler($edits));
		$args = ['title' => 'New form', 'description' => 'Description', 'questions' => [['type' => 'short', 'text' => 'Email', 'validation' => 'email'], ['type' => 'dropdown', 'text' => 'Choice', 'options' => ['A', str_repeat('z', 1024)]]]];
		$plan = $module->preview('forms_create_form', $args, 'alice');
		$settings = (new SettingsHarness())->flow($this, new PlanState((new InMemoryConfig())->mock($this)));
		$settingsPlans = [];
		foreach (SettingsHarness::arguments() as $tool => $arguments) {
			$settingsPlans[$tool] = $settings->preview($tool, $arguments, 'alice');
		}
		$shares = (new ShareHarness())->flow($this, new PlanState((new InMemoryConfig())->mock($this)));
		$sharePlans = [];
		foreach ([
			ShareFlow::ADD => ['recipient_type' => 'user', 'recipient_id' => 'carol', 'permissions' => ['submit', 'results']],
			ShareFlow::UPDATE => ['share_id' => 11, 'permissions' => ['submit', 'edit']],
			ShareFlow::REMOVE => ['share_id' => 11],
			ShareFlow::INSTANCE => ['permit_all_users' => true, 'show_to_all_users' => false],
		] as $tool => $arguments) {
			$sharePlans[$tool] = $shares->preview($tool, ['form_id' => 1] + $arguments, 'alice');
		}
		$links = (new LinkHarness())->flow($this, new PlanState((new InMemoryConfig())->mock($this)));
		$linkPlans = [
			LinkFlow::CREATE => $links->preview(LinkFlow::CREATE, ['form_id' => 1], 'alice'),
			LinkFlow::REVOKE => $links->preview(LinkFlow::REVOKE, ['form_id' => 1, 'share_id' => 5], 'alice'),
		];
		$clone = (new \OCA\Mcp\Tests\Unit\Modules\Forms\CloneHarness())->flow($this, new PlanState((new InMemoryConfig())->mock($this)));
		$delete = (new \OCA\Mcp\Tests\Unit\Modules\Forms\DeleteFormHarness())->flow($this, new PlanState((new InMemoryConfig())->mock($this)));
		$clonePlans = [
			'forms_delete_form' => $delete->preview(['form_id' => 5], 'alice'),
			'forms_clone_form' => $clone->preview('forms_clone_form', ['form_id' => 1], 'alice'),
			'forms_clone_question' => $clone->preview('forms_clone_question', ['form_id' => 1, 'question_id' => 4], 'alice'),
		];
		$this->assertEveryWriteToolHasAReadablePlan($module, ['forms_create_form' => $plan,
			'forms_update_question' => $module->preview('forms_update_question', ['form_id'=>1,'question_id'=>2,'changes'=>['text'=>str_repeat('q',2048)]], 'alice'),
			'forms_update_option' => $module->preview('forms_update_option', ['form_id'=>1,'question_id'=>2,'option_id'=>3,'changes'=>['text'=>str_repeat('o',1024)]], 'alice')]
			+ \OCA\Mcp\Tests\Unit\Modules\Forms\StructurePlans::all($this) + $settingsPlans + $sharePlans + $linkPlans + $clonePlans + ['forms_export_submissions' => [
				'path' => '/Reports/forms-1.csv', 'format' => 'csv', 'submissionCount' => 7, 'shared' => true,
				'access' => ['scope' => 'personal', 'ownerDisplayName' => 'Alice'],
				'audience' => ['userCount' => 1, 'mailCount' => 0, 'users' => ['bob'], 'mail' => [], 'public' => false, 'remote' => false, 'fullyEnumerated' => true],
				'notice' => \OCA\Mcp\Modules\Forms\Presentation\ResultsMessages::exportNotice(),
			]]);
		self::assertStringContainsString(str_repeat('z', 1024), $module->renderPlan('forms_create_form', $plan));
		self::assertSame(CreateFormRequest::of($args), $plan['after']);
	}
}
