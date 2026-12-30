<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);
namespace OCA\Mcp\Modules\Mail;

use OCA\Mcp\Access\Grants\{GrantPolicy, MailToolsAvailability};
use OCA\Mcp\Access\ResourceScope\{MailObjectScope, NativeMailAccounts};
use OCA\Mcp\Mcp\Tools\Discovery\ToolAccess;
use OCA\Mcp\Mcp\Tools\ModuleRegistration;
use OCA\Mcp\Modules\Mail\Integration\MailAttachmentProbe;
use OCA\Mcp\Modules\Mail\Integration\MailFlagBatchSupport;
use OCA\Mcp\Modules\Mail\Integration\MailProfileAvailability;
use OCA\Mcp\Modules\Mail\Integration\MailReplyProbe;
use OCA\Mcp\Modules\Mail\Integration\{MailGateway, MailMessageGateway, MailObjectAccounts, MailScopeAccounts, MailServices, ScopedMailGateway, ScopedMailMessageGateway};
use OCA\Mcp\Modules\Mail\Locating\MailResourceScope;
use OCA\Mcp\Modules\Mail\Reading\MailMessageReading;
use OCA\Mcp\Platform\Meetings\MeetingMailRead;
use OCA\Mcp\Platform\MyDay\MyDayMailRead;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use Psr\Container\ContainerInterface;

/**
 * Registers optional capabilities, the account-scoped tool boundaries, independent native account enumeration and
 * the Mail ports consumed by meeting preparation, MailCard and My Day. Work classes autowire through the scoped boundaries.
 */
final class MailRegistration implements ModuleRegistration {
	/** {@inheritDoc} */
	public function register(IRegistrationContext $context): void {
		$context->registerService(\OCA\Mcp\Modules\Mail\MailAttachmentCopies::class, static fn (ContainerInterface $c): \OCA\Mcp\Modules\Mail\MailAttachmentCopies => $c->get(Integration\MailLocalAttachmentCopies::class));
		$context->registerService(MailProfileAvailability::class, static fn (ContainerInterface $c): MailProfileAvailability => new MailProfileAvailability(
			$c->get(Integration\MailVersionProfile::class), $c->get(MailFlagBatchSupport::class),
			$c->get(\OCP\App\IAppManager::class), $c->get(Integration\MailSyncProfile::class),
		));
		$context->registerService(MailToolsAvailability::class, static fn (ContainerInterface $c): MailProfileAvailability => $c->get(MailProfileAvailability::class));
		$context->registerService(MailModule::class, static fn (ContainerInterface $c): MailModule => new MailModule($c, $c->get(MailProfileAvailability::class)));
		$context->registerService(NativeMailAccounts::class,
			static fn (ContainerInterface $c): NativeMailAccounts => new MailScopeAccounts($c->get(MailServices::class)));
		$context->registerService(MailObjectScope::class, static fn (ContainerInterface $c): MailObjectScope => new MailObjectAccounts(
			$c->get(MailResourceScope::class), $c->get(GrantPolicy::class), $c->get(MailGateway::class),
		));
		$context->registerService(MailGateway::class, static fn (ContainerInterface $c): MailGateway => new ScopedMailGateway(
			new MailGateway($c->get(MailServices::class)), $c->get(MailResourceScope::class),
		));
		$context->registerService(MailMessageGateway::class, static fn (ContainerInterface $c): MailMessageGateway => new ScopedMailMessageGateway(
			new MailMessageGateway($c->get(MailServices::class)), new MailGateway($c->get(MailServices::class)), $c->get(MailResourceScope::class),
		));
		$context->registerService(\OCA\Mcp\Modules\Mail\Creation\MailDraftHtmlPurifier::class,
			static fn () => new \OCA\Mcp\Modules\Mail\Integration\MailDraftHtmlEngine());
		$context->registerService(MeetingMailRead::class, static fn (ContainerInterface $c): MeetingMailRead => new MailMeetingSearch(
			$c->get(ToolAccess::class),
			$c->get(MailMessageReading::class),
			$c->get(Integration\MailGateway::class),
			$c->get(Integration\MailMessageGateway::class),
		));
		$context->registerService(\OCA\Mcp\Platform\MailCards\MailCardSource::class, static fn (ContainerInterface $c): \OCA\Mcp\Platform\MailCards\MailCardSource => $c->get(MailCardSourceSteps::class));
		$context->registerService(\OCA\Mcp\Platform\MailCards\MailAttachmentSave::class, static fn (ContainerInterface $c): \OCA\Mcp\Platform\MailCards\MailAttachmentSave => $c->get(MailAttachmentSaveSteps::class));
		$context->registerService(Sending\MailDraftSnapshot::class,
			static fn (ContainerInterface $c): Sending\MailDraftSnapshot => new Integration\MailDraftSource(
				$c->get(MailServices::class), $c->get(Reading\MailBodyPreflight::class), $c->get(Integration\MailDraftMime::class),
				$c->get(Locating\MailMessageLocator::class),
			));
		$context->registerService(MyDayMailRead::class, static fn (ContainerInterface $c): MyDayMailRead => $c->get(MailMyDay::class));
	}

	/** {@inheritDoc} */
	public function probes(): array { return [MailAttachmentProbe::class, MailReplyProbe::class, MailFlagBatchSupport::class]; }
}
