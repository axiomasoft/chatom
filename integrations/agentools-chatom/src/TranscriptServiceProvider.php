<?php

declare(strict_types=1);

namespace AgenTools\Chatom;

use AgenTools\Chatom\Bridge\AgentRouteGuard;
use AgenTools\Chatom\Bridge\BridgeAccess;
use AgenTools\Chatom\Bridge\BridgeScope;
use AgenTools\Chatom\Bridge\IncomingDelivery;
use AgenTools\Chatom\Bridge\OutgoingDelivery;
use AgenTools\Chatom\Bridge\UnavailableBridge;
use AgenTools\Chatom\Contracts\AssistantDirectory;
use AgenTools\Chatom\Contracts\IncomingInbox;
use AgenTools\Chatom\Contracts\IncomingSelection;
use AgenTools\Chatom\Contracts\OwnerDeliveryGate;
use AgenTools\Chatom\Contracts\OwnerVisibility;
use AgenTools\Chatom\Contracts\ResponseAuthority;
use AgenTools\Chatom\Contracts\SourceInvalidator;
use AgenTools\Chatom\Lifecycle\SourceLifecycle;
use AgenTools\Chatom\Lifecycle\UnavailableInvalidator;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Plugins\Plugins;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Closure;
use Illuminate\Support\ServiceProvider;

final class TranscriptServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Plugins::add($this->app, TranscriptPlugin::class);
        foreach ([AssistantDirectory::class, OwnerVisibility::class, ResponseAuthority::class] as $contract) {
            $this->app->bindIf($contract, UnavailableOwners::class);
        }
        foreach ([IncomingSelection::class, IncomingInbox::class, OwnerDeliveryGate::class] as $contract) {
            $this->app->bindIf($contract, UnavailableBridge::class);
        }
        $this->app->bindIf(SourceInvalidator::class, UnavailableInvalidator::class);
        $this->app->bindIf(AgentRouteGuard::class, static fn ($app): AgentRouteGuard => AgentRouteGuard::forSpace(
            transactions: $app->make(SpaceTransactions::class),
            spaces: $app->make(SpaceDefinitions::class),
            actors: $app->make(ActorDirectory::class),
            scope: $app->make(BridgeScope::class),
            inbox: $app->make(IncomingInbox::class),
            selection: $app->make(IncomingSelection::class),
            messages: $app->make(MessageSnapshotReader::class),
            lifecycle: $app->make(SourceLifecycle::class),
            access: $app->make(BridgeAccess::class),
        ));
        $this->app->bindIf(IncomingDelivery::class, static function ($app): IncomingDelivery {
            $legacyLookup = null;
            if ($app->bound(IncomingDelivery::LEGACY_RECONCILER_BINDING)) {
                $resolved = $app->make(IncomingDelivery::LEGACY_RECONCILER_BINDING);
                if ($resolved instanceof Closure) {
                    $legacyLookup = $resolved;
                } elseif (is_callable($resolved)) {
                    $legacyLookup = Closure::fromCallable($resolved);
                }
            }

            $legacyWritersFenced = false;
            if ($app->bound(IncomingDelivery::LEGACY_WRITERS_FENCED_BINDING)) {
                $fenced = $app->make(IncomingDelivery::LEGACY_WRITERS_FENCED_BINDING);
                if ($fenced instanceof Closure) {
                    $fenced = $fenced();
                }
                $legacyWritersFenced = $fenced === true;
            }

            return new IncomingDelivery(
                inbox: $app->make(IncomingInbox::class),
                access: $app->make(BridgeAccess::class),
                messages: $app->make(MessageSnapshotReader::class),
                actors: $app->make(ActorDirectory::class),
                routeGuard: $app->make(AgentRouteGuard::class),
                legacyReceiptLookup: $legacyLookup,
                legacyWritersFenced: $legacyWritersFenced,
            );
        });
        $this->app->bindIf(OutgoingDelivery::class, static fn ($app): OutgoingDelivery => OutgoingDelivery::forSpace(
            messages: $app->make(Messages::class),
            owner: $app->make(OwnerDeliveryGate::class),
            access: $app->make(BridgeAccess::class),
            transactions: $app->make(SpaceTransactions::class),
            spaces: $app->make(SpaceDefinitions::class),
        ));
        // A real consumer explicitly registers AssistantProvider in its actor provider list.
    }
}
