<?php

declare(strict_types=1);

namespace AgenTools\Chatom;

use AgenTools\Chatom\Bridge\UnavailableBridge;
use AgenTools\Chatom\Contracts\AssistantDirectory;
use AgenTools\Chatom\Contracts\IncomingInbox;
use AgenTools\Chatom\Contracts\IncomingSelection;
use AgenTools\Chatom\Contracts\OwnerDeliveryGate;
use AgenTools\Chatom\Contracts\OwnerVisibility;
use AgenTools\Chatom\Contracts\ResponseAuthority;
use AgenTools\Chatom\Contracts\SourceInvalidator;
use AgenTools\Chatom\Lifecycle\UnavailableInvalidator;
use Chatom\Plugins\Plugins;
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
        // A real consumer explicitly registers AssistantProvider in its actor provider list.
    }
}
