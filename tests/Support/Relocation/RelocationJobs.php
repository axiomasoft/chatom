<?php

declare(strict_types=1);

namespace Chatom\Tests\Support\Relocation;

use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Fixtures\Schema\Populated\PopulatedBaseline;
use Chatom\Tests\Fixtures\Schema\Populated\PopulatedModules;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Closure;
use FilesystemIterator;
use Illuminate\Contracts\Queue\ShouldQueue;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Queued jobs of the modules and the core adapters, found by namespace wherever their files live (the FQCN does not
 * change when a module moves), and how the rehearsal builds each one on the populated rows.
 */
final class RelocationJobs
{
    /** @var array<string, string> namespace => rehearsal owner */
    public const array OWNERS = [
        'Chatom\\Attachments\\' => 'attachments',
        'Chatom\\Webhooks\\' => 'webhooks',
        'Chatom\\Poll\\' => 'poll',
        'Chatom\\VoiceMessage\\' => 'voice-message',
        'Chatom\\Forum\\' => 'forum',
        'Chatom\\Broadcasting\\' => 'core-adapters',
        'Chatom\\Presence\\' => 'core-adapters',
        'Chatom\\Search\\' => 'core-adapters',
    ];

    /**
     * Every ShouldQueue class of a module or core adapter namespace among the package sources.
     *
     * @return array<class-string, string> class => owner, sorted
     */
    public static function discover(): array
    {
        $root = dirname(__DIR__, 3);
        $found = [];

        foreach ([...glob($root.'/packages/*/src', GLOB_ONLYDIR) ?: [], ...glob($root.'/packages/core/modules/*/src', GLOB_ONLYDIR) ?: []] as $directory) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }

                $class = self::declaredClass((string) file_get_contents($file->getPathname()));
                $owner = $class === null ? null : self::owner($class);

                if ($owner !== null && class_exists($class) && is_subclass_of($class, ShouldQueue::class)) {
                    $found[$class] = $owner;
                }
            }
        }
        ksort($found);

        return $found;
    }

    public static function owner(string $class): ?string
    {
        foreach (self::OWNERS as $namespace => $owner) {
            if (str_starts_with($class, $namespace)) {
                return $owner;
            }
        }

        return null;
    }

    /** The snapshot file of a job: `jobs/<owner>-<Class>.txt`. */
    public static function file(string $class): string
    {
        $owner = self::owner($class) ?? throw new RuntimeException("[{$class}] belongs to no rehearsal owner.");

        return 'jobs/'.$owner.'-'.substr($class, (int) strrpos($class, '\\') + 1).'.txt';
    }

    /**
     * The job as the module queues it for the populated rows: ids and the space only.
     *
     * @return array<class-string, Closure(): object>
     */
    public static function factories(): array
    {
        return [
            DeliverWebhook::class => static fn (): object => new DeliverWebhook((string) PopulatedModules::DELIVERY, SpaceId::from(PopulatedBaseline::CRM)),
        ];
    }

    private static function declaredClass(string $source): ?string
    {
        if (preg_match('/^namespace\s+([^;]+);/m', $source, $namespace) !== 1
            || preg_match('/^(?:final\s+|abstract\s+|readonly\s+)*class\s+(\w+)/m', $source, $class) !== 1) {
            return null;
        }

        return $namespace[1].'\\'.$class[1];
    }
}
