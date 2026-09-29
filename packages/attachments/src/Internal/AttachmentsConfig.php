<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal;

use Chatom\Spaces\Space;

final class AttachmentsConfig
{
    public static function disk(): ?string
    {
        $disk = config('chatom-attachments.disk');

        return is_string($disk) && $disk !== '' ? $disk : null;
    }

    public static function setting(Space $space, string $key, mixed $default = null): mixed
    {
        return $space->settingValue('attachments.'.$key) ?? config('chatom-attachments.'.$key, $default);
    }
}
