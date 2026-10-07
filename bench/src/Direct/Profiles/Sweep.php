<?php

declare(strict_types=1);

namespace Chatom\Bench\Direct\Profiles;

use Chatom\Attachments\Internal\Settings\AttachmentSettings;
use Chatom\Bench\Direct\Concerns\AccessesSpace;
use Chatom\Bench\Direct\Profile;
use Chatom\Bench\Direct\Stage;
use Chatom\ChatManager;
use Chatom\Storage\Contracts\AddressableStorageDriver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use LogicException;

/** D-SWEEP: one run of `chatom:attachments:sweep` over the seeded staging uploads; the operation is the whole command. */
final class Sweep extends Profile
{
    use AccessesSpace;

    private int $n = 0;

    private int $pending = 0;

    private ?string $exitPath = null;

    /** @var list<string> */
    private array $keys = [];

    /** @var array{command_exit: int|null, pending: int, cleanup_status: string, staging_keys?: list<string>, remaining_keys?: list<string>}|null */
    private ?array $cleanup = null;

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
        $this->exitPath = tempnam(sys_get_temp_dir(), 'bench-sweep-exit-');
        $this->keys = [];
        $this->cleanup = null;
        $this->db()->table($this->table('attachments'))->where('name', 'like', 'staging-%')->update(['state' => 'staging']);
        // Give every staging row a real blob, so the sweep deletes something through the storage driver.
        $driver = resolve(ChatManager::class)->storageDriver();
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
            $this->keys[] = $key;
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
        $exit = Artisan::call('chatom:attachments:sweep', ['--minutes' => 60]);
        file_put_contents($this->exitPath ?? throw new LogicException('Bench profile must be prepared and booted before use.'), (string) $exit);

        // Command latency remains an observation; the separately recorded outcome determines cleanup success.
        return 'sweep';
    }

    public function finish(Stage $stage): void
    {
        $saved = (string) file_get_contents($this->exitPath ?? throw new LogicException('Bench profile must be prepared and booted before use.'));
        $exit = $saved === '' ? null : (int) $saved;
        unlink($this->exitPath ?? throw new LogicException('Bench profile must be prepared and booted before use.'));
        $disk = Storage::disk(resolve(AttachmentSettings::class)->disk);
        $remaining = array_values(array_filter($this->keys, $disk->exists(...)));
        $this->pending = $this->db()->table($this->table('attachments'))->where('name', 'like', 'staging-%')->where('state', 'staging')->count();
        $this->cleanup = ['command_exit' => $exit, 'pending' => $this->pending, 'cleanup_status' => $exit === 0 && $this->pending === 0 && $remaining === [] ? 'healthy' : 'failed', 'staging_keys' => $this->keys, 'remaining_keys' => $remaining];
    }

    public function outcome(): ?array
    {
        return $this->cleanup;
    }

    public function params(): array
    {
        return ['staging_rows' => $this->tier->stagingAttachments, 'minutes' => 60, 'model' => 'single'];
    }
}
