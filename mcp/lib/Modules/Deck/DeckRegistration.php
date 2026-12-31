<?php

/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck;

use OCA\Mcp\Access\Excluding\DeckCollections;
use OCA\Mcp\Access\Excluding\Cards\{CardNativeAdmission, CardProtectionCommands, CardProtectionUndo, CardProtections, CardRuleActivation, CardRuleCommands, CardRuleConfig, CardRuleEnforcement, CardRuleTransaction, CardRuleUndo};
use OCA\Mcp\Access\Excluding\Personal\PersonalCardCandidates;
use OCA\Mcp\Access\Policy\PolicyWriter;
use OCA\Mcp\Modules\Deck\Integration\{DeckServiceContext, PersonalCardCandidatesAdapter};
use OCA\Mcp\Access\ResourceScope\DeckScopeResources;
use OCP\{ISession, IUserSession};
use OCA\Mcp\Modules\Deck\Integration\DeckCollectionMetadata;
use OCA\Mcp\Mcp\Tools\ModuleRegistration;
use OCA\Mcp\Modules\Deck\Integration\DeckCapabilities;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use Psr\Container\ContainerInterface;
use OCA\Mcp\Modules\Deck\Integration\DeckGatewayInterface;
use OCA\Mcp\Modules\Deck\Integration\DeckServiceGateway;
use OCP\AppFramework\Utility\ITimeFactory;
use OCA\Mcp\Platform\Time\UserTimezone;
use OCP\IConfig;

/** Registers the unchanged lazy Deck gateway, Talk card port, the Deck reader of a meeting preparation, the card step of a mail card and native dependency probe. */
final class DeckRegistration implements ModuleRegistration {
	/**
	 * {@inheritDoc}
	 * @param IRegistrationContext $context Nextcloud bootstrap registration context
	 * @return void
	 */
	public function register(IRegistrationContext $context): void {
		$context->registerService(\OCA\Mcp\Access\Grants\DeckMembershipAvailability::class, static fn (ContainerInterface $c): DeckCapabilities => $c->get(DeckCapabilities::class));
		$context->registerService(DeckServiceContext::class, static fn (ContainerInterface $c): DeckServiceContext => new DeckServiceContext($c, $c->get(ISession::class)));
		$context->registerService(CardProtections::class, static fn (ContainerInterface $c): CardProtections => $c->get(CardRuleEnforcement::class));
		$context->registerService(CardProtectionCommands::class, static fn (ContainerInterface $c): CardProtectionCommands => $c->get(CardRuleCommands::class));
		$context->registerService(CardProtectionUndo::class, static fn (ContainerInterface $c): CardProtectionUndo => $c->get(CardRuleUndo::class));
		$context->registerService(CardRuleTransaction::class, static fn (ContainerInterface $c): CardRuleTransaction => new CardRuleTransaction(
			$c->get(PolicyWriter::class), $c->get(CardRuleConfig::class), $c->get(CardRuleActivation::class),
		));
		$context->registerService(PersonalCardCandidatesAdapter::class, static fn (ContainerInterface $c): PersonalCardCandidatesAdapter => new PersonalCardCandidatesAdapter(
			new DeckServiceContext($c, $c->get(ISession::class)), $c->get(IUserSession::class), $c->get(DeckScopeResources::class),
		));
		$context->registerService(CardNativeAdmission::class, static fn (ContainerInterface $c): CardNativeAdmission => $c->get(PersonalCardCandidatesAdapter::class));
		$context->registerService(PersonalCardCandidates::class, static fn (ContainerInterface $c): PersonalCardCandidates => $c->get(PersonalCardCandidatesAdapter::class));

		// The Talk references read Deck cards through the same gateway the Deck tools use; it resolves Deck lazily.
		// SC-DK: every door to Deck is narrowed to the caller's board scope before the native gateway.
		$context->registerService(\OCA\Mcp\Modules\Deck\Integration\ParentBoards::class, static fn (ContainerInterface $c): \OCA\Mcp\Modules\Deck\Integration\ParentBoards => new \OCA\Mcp\Modules\Deck\Integration\NativeParentBoards(
			new \OCA\Mcp\Modules\Deck\Integration\DeckServiceContext($c, $c->get(\OCP\ISession::class)),
		));
		$context->registerService(DeckCollections::class, static fn (ContainerInterface $c): DeckCollections => $c->get(DeckCollectionMetadata::class));
		$context->registerService(DeckGatewayInterface::class, static fn (ContainerInterface $c): DeckGatewayInterface => new \OCA\Mcp\Modules\Deck\Integration\ScopedDeckGateway(new DeckServiceGateway(
			$c,
			$c->get(ITimeFactory::class),
			new UserTimezone($c->get(IConfig::class)),
			$c->get(\OCP\ISession::class),
		), $c->get(\OCA\Mcp\Modules\Deck\Checking\BoardScope::class), $c->get(\OCA\Mcp\Modules\Deck\Integration\ParentBoards::class)));
		$context->registerService(Integration\AlignmentBoards::class, static fn (ContainerInterface $c): Integration\AlignmentBoards => new Integration\AlignmentBoards(
			$c->get(DeckServiceContext::class), $c->get(Checking\BoardScope::class), $c->get(DeckGatewayInterface::class)->boardLabels(),
		));
		$context->registerService(\OCA\Mcp\Modules\Deck\Integration\CardStatusGatewayInterface::class, static fn (ContainerInterface $c): \OCA\Mcp\Modules\Deck\Integration\CardStatusGatewayInterface => new \OCA\Mcp\Modules\Deck\Checking\ScopedCardStatusGateway(new \OCA\Mcp\Modules\Deck\Integration\CardStatusGateway(
			new \OCA\Mcp\Modules\Deck\Integration\DeckServiceContext($c, $c->get(\OCP\ISession::class)), $c->get(IConfig::class),
		), $c->get(\OCA\Mcp\Modules\Deck\Checking\BoardScope::class), $c->get(\OCA\Mcp\Modules\Deck\Integration\ParentBoards::class)));
		$context->registerService(\OCA\Mcp\Access\References\ReadableDeckCard::class, static fn (ContainerInterface $c): \OCA\Mcp\Access\References\ReadableDeckCard => $c->get(\OCA\Mcp\Modules\Deck\DeckCardReference::class));
		$context->registerService(\OCA\Mcp\Platform\Meetings\MeetingDeckRead::class, static fn (ContainerInterface $c): \OCA\Mcp\Platform\Meetings\MeetingDeckRead => new DeckMeetingCards(
			$c->get(\OCA\Mcp\Mcp\Tools\Discovery\ToolAccess::class),
			$c->get(DeckExecutionContext::class),
			new \OCA\Mcp\Modules\Deck\Checking\ScopedAssignedCardLookup($c->get(\OCA\Mcp\Modules\Deck\Integration\AssignedCards::class),
				$c->get(\OCA\Mcp\Modules\Deck\Checking\BoardScope::class), $c->get(\OCA\Mcp\Modules\Deck\Integration\ParentBoards::class)),
		));
		$context->registerService(\OCA\Mcp\Access\ResourceScope\DeckObjectScope::class, static fn (ContainerInterface $c): \OCA\Mcp\Access\ResourceScope\DeckObjectScope => $c->get(\OCA\Mcp\Modules\Deck\Checking\DeckObjectBoards::class));
		$context->registerService(\OCA\Mcp\Access\ResourceScope\DeckScopeResources::class, static fn (ContainerInterface $c): \OCA\Mcp\Access\ResourceScope\DeckScopeResources => new \OCA\Mcp\Modules\Deck\Integration\DeckBoardResources($c));
		$context->registerService(\OCA\Mcp\Platform\MailCards\DeckCardCreate::class, static fn (ContainerInterface $c): \OCA\Mcp\Platform\MailCards\DeckCardCreate => $c->get(DeckCardCreateSteps::class));
	}

	/**
	 * {@inheritDoc}
	 * @return list<class-string<\OCA\Mcp\Mcp\Tools\CapabilityProbe>> unchanged Deck capability probe
	 */
	public function probes(): array { return [DeckCapabilities::class]; }
}
