<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Nodes;

final class ActionCodec extends ReferenceCodec
{
    protected const array OWNERS = ['actions'];

    public const string FALLBACK = '[Action]';
}
