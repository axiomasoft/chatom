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
        // PHPStan checks implements clauses in the enclosing file scope, before entering the class.
        // Only these concrete dual-ABI implementations may declare the retained legacy contracts there.
        if ($scope->getClassReflection() === null && $scope->getFunction() === null) {
            foreach ([
                '/packages/core/src/Channels/Internal/Services/RepositoryChannelLookup.php',
                '/packages/core/src/Messages/Internal/Services/RepositoryMessageLookup.php',
                '/packages/core/src/Agents/Internal/Services/MessageAgentReply.php',
                '/packages/core/src/Audit/Internal/DatabaseAuditRecorder.php',
                '/packages/core/src/Audit/Internal/Services/RecordingAuditRecorder.php',
                '/packages/testkit/src/Internal/Compatibility/LegacyAgentHandler.php',
            ] as $implementation) {
                if (str_ends_with(str_replace('\\', '/', $scope->getFile()), $implementation)) {
                    return true;
                }
            }
        }

        return self::allows($scope->getClassReflection()?->getName());
    }

    public static function allows(?string $class): bool
    {
        return in_array($class, [
            // Descriptor metadata accepts both host legacy handlers and V2 owners; it invokes neither.
            'Chatom\\Documents\\NodeDefinition',
            'Chatom\\Agents\\Internal\\Compatibility\\LegacyHostAgentAdapter',
            'Chatom\\Agents\\Internal\\Services\\MessageAgentReply',
            'Chatom\\Audit\\Internal\\LegacyHostAuditAdapter',
            'Chatom\\Testkit\\Internal\\Compatibility\\LegacyAgentHandler',
            'Chatom\\Documents\\Internal\\Compatibility\\LegacyHostExtensionAdapter',
            'Chatom\\Messages\\Internal\\Compatibility\\LegacyHostReadAdapters',
            'Chatom\\Messages\\Internal\\Compatibility\\LegacyHostMessageFacts',
            'Chatom\\Messages\\Internal\\Compatibility\\LegacyHostPurgeAdapter',
        ], true);
    }
}
