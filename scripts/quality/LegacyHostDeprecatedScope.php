<?php

declare(strict_types=1);

namespace ChatomTooling\Quality;

use PHPStan\Analyser\Scope;
use PHPStan\Rules\Deprecations\DeprecatedScopeResolver;

/** Legacy contracts remain callable only at these explicit host compatibility boundaries. */
final class LegacyHostDeprecatedScope implements DeprecatedScopeResolver
{
    public function isScopeDeprecated(Scope $scope): bool
    {
        return self::allows($scope->getClassReflection()?->getName());
    }

    public static function allows(?string $class): bool
    {
        return in_array($class, [
            // Descriptor metadata accepts both host legacy handlers and V2 owners; it invokes neither.
            'Chatom\\Documents\\NodeDefinition',
            'Chatom\\Agents\\Internal\\Compatibility\\LegacyHostAgentAdapter',
            'Chatom\\Agents\\Internal\\Services\\MessageAgentReply',
            'Chatom\\Documents\\Internal\\Compatibility\\LegacyHostExtensionAdapter',
            'Chatom\\Messages\\Internal\\Compatibility\\LegacyHostMessageFacts',
            'Chatom\\Messages\\Internal\\Compatibility\\LegacyHostPurgeAdapter',
        ], true);
    }
}
