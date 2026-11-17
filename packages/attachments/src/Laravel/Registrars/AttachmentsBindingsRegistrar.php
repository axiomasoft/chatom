<?php

declare(strict_types=1);

namespace Chatom\Attachments\Laravel\Registrars;

use Chatom\Attachments\Contracts\Internal\AttachmentStoreRepository;
use Chatom\Attachments\Internal\Persistence\EloquentAttachmentStoreRepository;
use Illuminate\Contracts\Foundation\Application;
use Packman\Attributes\Internal;
use Packman\Foundation\Concerns\RegistersNothingOnBoot;
use Packman\Foundation\Contracts\PackageRegistrar;

/** Registers internal repository bindings for Chatom attachments. */
#[Internal('Package registrar invoked by AttachmentsServiceProvider.')]
final class AttachmentsBindingsRegistrar implements PackageRegistrar
{
    use RegistersNothingOnBoot;

    public function register(Application $app): void
    {
        $app->bind(AttachmentStoreRepository::class, EloquentAttachmentStoreRepository::class);
    }
}
