<?php

declare(strict_types=1);

use Chatom\Attachments\Models\Attachment;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Concerns\HasChatomPanel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;

class ScopeWorkAlphaChannel extends Channel
{
    use HasChatomPanel;

    protected string $chatomPanel = 'alpha';

    protected string $chatomEntity = 'channels';
}

class ScopeWorkAlphaMember extends ChannelMember
{
    use HasChatomPanel;

    protected string $chatomPanel = 'alpha';

    protected string $chatomEntity = 'members';
}

class ScopeWorkAlphaMessage extends Message
{
    use HasChatomPanel;

    protected string $chatomPanel = 'alpha';

    protected string $chatomEntity = 'messages';
}

class ScopeWorkAlphaAttachment extends Attachment
{
    use HasChatomPanel;

    protected string $chatomPanel = 'alpha';

    protected string $chatomEntity = 'attachments';
}

class ScopeWorkBetaChannel extends Channel
{
    use HasChatomPanel;

    protected string $chatomPanel = 'beta';

    protected string $chatomEntity = 'channels';
}

class ScopeWorkBetaMember extends ChannelMember
{
    use HasChatomPanel;

    protected string $chatomPanel = 'beta';

    protected string $chatomEntity = 'members';
}

class ScopeWorkBetaMessage extends Message
{
    use HasChatomPanel;

    protected string $chatomPanel = 'beta';

    protected string $chatomEntity = 'messages';
}

class ScopeWorkBetaAttachment extends Attachment
{
    use HasChatomPanel;

    protected string $chatomPanel = 'beta';

    protected string $chatomEntity = 'attachments';
}
