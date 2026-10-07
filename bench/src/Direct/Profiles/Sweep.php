<?php

declare(strict_types=1);

namespace Chatom\Bench\Direct\Profiles;

use Chatom\Bench\Direct\Concerns\AccessesSpace;
use Chatom\Bench\Direct\Profile;
use Chatom\Bench\Direct\Stage;
use Chatom\ChatManager;
use Chatom\Storage\Contracts\AddressableStorageDriver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;

/** D-SWEEP: one run of `chatom:attachments:sweep` over the seeded staging uploads; the operation is the whole command. */
final class Sweep extends Profile
{
    use AccessesSpace;

    private int $n = 0;

    private int $pending = 0;

    public function id(): string
    {
        return 'D-SWEEP';
    }

    public function primaryOp(): string
    {
        return 'sweep';
    }

    public function opName(): string
    {
        return 'sweep';
    }

    public function stages(): array
    {
        return [new Stage('', 1, 0.0, null)];
    }

    public function prepare(Stage $stage): void
    {
        $this->db()->table($this->table('attachments'))->where('name', 'like', 'staging-%')->update(['state' => 'staging']);

        // Give every staging row a real blob, so the sweep deletes something through the storage driver.
        $driver = app(ChatManager::class)->storageDriver();
        $path = tempnam(sys_get_temp_dir(), 'bench-blob');
        file_put_contents($path, 'bench');
        $file = new UploadedFile($path, 'staging.bin', 'application/octet-stream', null, true);

        foreach ($this->db()->table($this->table('attachments'))->where('name', 'like', 'staging-%')->pluck('name', 'id') as $id => $_) {
            // Upload's identity: the disk-relative key chosen up front, written with storeAt().
            if ($driver instanceof AddressableStorageDriver) {
                $key = 'chatom/bench-staging/'.$id;
                $driver->storeAt($file, $key);
            } else {
                $key = $driver->store($file, 'chatom/bench-staging');
            }

            $this->db()->table($this->table('attachments'))->where('id', $id)->update(['storage_key' => $key]);
        }

        unlink($path);
    }

    public function boot(int $worker, Stage $stage): void
    {
        $this->n = 0;
    }

    public function iteration(int $worker): ?string
    {
        if ($this->n++ > 0) {
            return null;
        }

        // Exit 1 means "rows left pending retry": a real outcome of the command (see `pending_after_last_rep`), not a failed measurement.
        Artisan::call('chatom:attachments:sweep', ['--minutes' => 60]);

        return 'sweep';
    }

    public function finish(Stage $stage): void
    {
        $this->pending = $this->db()->table($this->table('attachments'))->where('name', 'like', 'staging-%')->where('state', 'staging')->count();
    }

    public function params(): array
    {
        return ['staging_rows' => $this->tier->stagingAttachments, 'minutes' => 60, 'pending_after_last_rep' => $this->pending, 'model' => 'single'];
    }
}
