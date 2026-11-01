<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Nodes;

final class CitationCodec extends ReferenceCodec
{
    protected const array OWNERS = ['chatom', 'knowledge'];

    public const string FALLBACK = '[Citation]';
}
