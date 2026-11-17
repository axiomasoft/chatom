<?php

declare(strict_types=1);

namespace Chatom\Documents\Internal\Pipeline;

use Chatom\Documents\NodeDefinition;
use Chatom\Messages\Models\Message;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ResolvedNode
{
    public function __construct(public Message $message, public NodeDefinition $definition, public Model $instance, public object $handler, public int $version) {}
}
