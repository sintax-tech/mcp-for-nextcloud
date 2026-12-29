<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Forms;

namespace OCA\Mcp\Tests\Unit\Modules\Forms;

require_once __DIR__ . '/CloneHarness.php';

use OCA\Forms\Constants;
use OCA\Forms\Db\Form;
use OCA\Mcp\Modules\Forms\Integration\{FormDirectLinks, FormsServices, NativeActivityLink};
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** An Activity item never turns a submission or results permission into an editor link. */
final class NativeActivityLinkTest extends TestCase {
	#[DataProvider('permissions')]
	public function testOnlyAnEditorGetsTheAuthenticatedFormRoute(array $permissions, ?string $expected): void {
		$native = new class($permissions) {
			public function __construct(private array $permissions) {}
			public function getFormIfAllowed(int $id, string $permission): Form {
				TestCase::assertSame([7, Constants::PERMISSION_SUBMIT], [$id, $permission]);
				$form = new Form();
				$form->setHash("test-fixture");
				return $form;
			}
			public function getPermissions(Form $form): array { return $this->permissions; }
		};
		$services = $this->createMock(FormsServices::class);
		$services->expects($this->once())->method('open')->with('alice')->willReturn(['service' => $native]);
		$urls = $this->createMock(IURLGenerator::class);
		$urls->expects($expected === null ? $this->never() : $this->once())->method('linkToRouteAbsolute')
			->with('forms.page.views', ['hash' => 'test-fixture', 'view' => 'edit'])->willReturn('https://nextcloud.test/forms/test-fixture/edit');
		self::assertSame($expected, (new NativeActivityLink($services, new FormDirectLinks($urls)))->url('alice', 7));
	}

	public static function permissions(): iterable {
		yield 'submit and results only' => [[Constants::PERMISSION_SUBMIT, 'results'], null];
		yield 'editor' => [[Constants::PERMISSION_EDIT], 'https://nextcloud.test/forms/test-fixture/edit'];
	}
}
