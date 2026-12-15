<?php

declare(strict_types=1);

namespace Chatom\Attachments\Internal\Console;

use Chatom\Attachments\Enums\MediaState;
use Chatom\Attachments\Models\Attachment;
use Chatom\ChatManager;
use Chatom\Configuration\Data\DriverSettings;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Packman\Attributes\Internal;
use Throwable;

/** Reclaim blobs left by uploads interrupted before validation completed. */
#[Internal]
final class SweepAttachmentsCommand extends Command
{
    protected $signature = 'chatom:attachments:sweep {--minutes=60 : Minimum age of an unfinished upload} {--validated-minutes= : Optional age for unused validated uploads}';

    protected $description = 'Delete abandoned attachment blobs and mark their staging rows deleted';

    public function handle(SpaceDefinitions $spaces, SpaceTransactions $transactions, ChatManager $manager, DriverSettings $drivers): int
    {
        $minutes = filter_var($this->option('minutes'), FILTER_VALIDATE_INT);

        if ($minutes === false || $minutes < 0) {
            $this->components->error('The --minutes option must be a nonnegative integer.');

            return self::FAILURE;
        }

        $validatedOption = $this->option('validated-minutes');
        $validatedMinutes = $validatedOption === null ? null : filter_var($validatedOption, FILTER_VALIDATE_INT);

        if ($validatedMinutes === false || ($validatedMinutes !== null && $validatedMinutes < 0)) {
            $this->components->error('The --validated-minutes option must be a nonnegative integer.');

            return self::FAILURE;
        }

        $cutoff = now()->subMinutes($minutes);
        $validatedCutoff = $validatedMinutes === null ? null : now()->subMinutes($validatedMinutes);
        $visited = [];
        $cleaned = 0;
        $failed = 0;

        foreach ($spaces->all() as $space) {
            $location = $space->connectionName().'|'.$space->table('attachments');

            if (isset($visited[$location])) {
                continue;
            }

            $visited[$location] = true;
            $spaceId = SpaceId::from($space->getId());
            $connection = $transactions->connection($spaceId);

            if (! $connection->getSchemaBuilder()->hasTable($space->table('attachments'))) {
                continue;
            }

            /** @var class-string<Attachment> $class */
            $class = $space->model('attachment');
            $model = new $class;

            // A space without a model of its own would sweep the default space's table: its rows stay until one is bound.
            if ($model->getTable() !== $space->table('attachments')) {
                continue;
            }

            $model->newQuery()
                ->tap(static fn (Builder $query) => $query->getQuery()->whereNull('message_id'))
                ->where(function (Builder $query) use ($cutoff, $validatedCutoff): void {
                    $query->where(function (Builder $unfinished) use ($cutoff): void {
                        $unfinished->tap(static fn (Builder $query) => $query->getQuery()->whereIn('state', [MediaState::Staging->value, MediaState::Failed->value]))
                            ->where('created_at', '<=', $cutoff);
                    });

                    if ($validatedCutoff !== null) {
                        $query->orWhere(function (Builder $validated) use ($validatedCutoff): void {
                            $validated->where('state', MediaState::Validated->value)
                                ->where('created_at', '<=', $validatedCutoff);
                        });
                    }
                })
                ->chunkById(200, function ($rows) use ($model, $space, $spaceId, $transactions, $manager, $drivers, $cutoff, $validatedCutoff, &$cleaned, &$failed): void {
                    foreach ($rows as $row) {
                        try {
                            $outcome = $transactions->run($spaceId, function () use ($model, $row, $space, $manager, $drivers, $cutoff, $validatedCutoff): string {
                                $locked = $model->newQuery()->whereKey($row->getKey())->tap(static fn (Builder $query) => $query->getQuery()->lockForUpdate())->first();

                                if (! $locked instanceof Attachment
                                    || $locked->message_id !== null
                                    || $locked->created_at === null) {
                                    return 'skipped';
                                }

                                $eligible = match ($locked->state) {
                                    MediaState::Staging, MediaState::Failed => $locked->created_at->lessThanOrEqualTo($cutoff),
                                    MediaState::Validated => $validatedCutoff !== null && $locked->created_at->lessThanOrEqualTo($validatedCutoff),
                                    default => false,
                                };

                                if (! $eligible) {
                                    return 'skipped';
                                }

                                $name = ($locked->storage_driver !== null && $locked->storage_driver !== '' ? $locked->storage_driver : null) ?? ($space->driverOverride('storage') ?? $drivers->storage);
                                $driver = $manager->storageDriver($name);

                                if ($locked->storage_key !== null && ! $driver->delete($locked->storage_key)) {
                                    return 'failed';
                                }

                                $locked->state = MediaState::Deleted;
                                $locked->save();

                                return 'cleaned';
                            });

                            if ($outcome === 'failed') {
                                $failed++;
                            } elseif ($outcome === 'cleaned') {
                                $cleaned++;
                            }
                        } catch (Throwable) {
                            $failed++;
                        }
                    }
                });
        }

        $this->components->info("Cleaned {$cleaned} abandoned attachment(s); {$failed} pending retry.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
