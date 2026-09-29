<?php

declare(strict_types=1);

use Chatom\Attachments\Models\Attachment;
use Chatom\Channels\Models\Channel;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;
use Chatom\Spaces\Space;

class TxnAlphaChannel extends Channel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'alpha';

    protected string $chatomEntity = 'channels';
}

class TxnAlphaMember extends ChannelMember
{
    use HasChatomSpace;

    protected string $chatomSpace = 'alpha';

    protected string $chatomEntity = 'members';
}

class TxnAlphaMessage extends Message
{
    use HasChatomSpace;

    protected string $chatomSpace = 'alpha';

    protected string $chatomEntity = 'messages';
}

class TxnAlphaAttachment extends Attachment
{
    use HasChatomSpace;

    protected string $chatomSpace = 'alpha';

    protected string $chatomEntity = 'attachments';
}

class TxnBoomPipe implements Stage
{
    public function handle(OperationContext $context): void
    {
        throw new RuntimeException('boom after persist on named connection');
    }
}

final class TransactionTestSpaceProvider extends ChatSpaceProvider
{
    public static Space $definition;

    public function space(Space $space): Space
    {
        return self::$definition;
    }
}
