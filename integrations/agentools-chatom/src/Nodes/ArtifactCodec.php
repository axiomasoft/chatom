<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Nodes;

final class ArtifactCodec extends ReferenceCodec
{
    protected const array OWNERS = ['files', 'artifacts'];

    public const string FALLBACK = '[Artifact]';
}
