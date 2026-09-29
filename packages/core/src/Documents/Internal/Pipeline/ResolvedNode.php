<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Pipeline;

use Chatom\Documents\Contracts\ExtensionHandler;
use Chatom\Documents\Data\ExtensionTypeDefinition;
use Chatom\Messages\Models\Message;
use Illuminate\Database\Eloquent\Model;

final readonly class ResolvedNode
{
    public function __construct(public Message $message, public ExtensionTypeDefinition $definition, public Model $instance, public ExtensionHandler $handler, public int $version) {}
}
