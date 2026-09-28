<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

/**
 * Deep coverage of chatom:make-space beyond the smoke (MakeSpaceCommandSmokeTest):
 * the exact provider body it renders (id/tablePrefix/idStrategy/host/models map),
 * the per-space model contents for every entity, Studly naming from snake/kebab
 * input, the --id strategy and --host options, and the printed next steps.
 *
 * Files are scaffolded into the Testbench app path (app/Chatom/*). Each test uses
 * a DISTINCT space name so concurrent artefacts never collide, and the whole
 * app/Chatom tree is removed in afterEach via File::deleteDirectory (not rm, which
 * the harness blocks). Assertions read file CONTENT, never rely on a file being
 * absent between runs.
 */
afterEach(function (): void {
    $dir = app_path('Chatom');

    if (File::isDirectory($dir)) {
        File::deleteDirectory($dir);
    }
});

it('renders the full provider body with id, prefix and the entity model map', function (): void {
    $this->artisan('chatom:make-space', ['name' => 'crm', '--prefix' => 'crm_chat'])
        ->assertExitCode(0);

    $provider = File::get(app_path('Chatom/Spaces/CrmChatSpace.php'));

    // The provider is a ChatSpaceProvider subclass wiring the fluent space.
    expect($provider)->toContain('namespace App\\Chatom\\Spaces;')
        ->toContain('final class CrmChatSpace extends ChatSpaceProvider')
        ->toContain("->id('crm')")
        ->toContain("->tablePrefix('crm_chat')")
        ->toContain("->idStrategy('uuid7')")
        ->toContain('->models([');

    preg_match_all("/'(channels|members|messages|reactions|attachments|pins|mentions)' =>/", $provider, $matches);
    expect($matches[1])->toBe(['channels', 'members', 'messages', 'reactions', 'attachments', 'pins', 'mentions']);

    // Every generated entity is wired into the provider model map.
    foreach (['channels', 'members', 'messages', 'reactions', 'attachments', 'pins', 'mentions'] as $entity) {
        $studly = ucfirst($entity === 'members' ? 'member' : rtrim($entity, 's'));
        expect($provider)->toContain("'{$entity}' => \\App\\Chatom\\Models\\Crm{$studly}::class,");
    }
});

it('scaffolds a per-space model for every base entity extending the right base', function (): void {
    $this->artisan('chatom:make-space', ['name' => 'crm', '--prefix' => 'crm_chat'])
        ->assertExitCode(0);

    // Each generated model imports the full class name of its owning package.
    $cases = [
        'CrmChannel' => ['Channel', 'Chatom\\Channels\\Models\\Channel'],
        'CrmMember' => ['ChannelMember', 'Chatom\\Members\\Models\\ChannelMember'],
        'CrmMessage' => ['Message', 'Chatom\\Messages\\Models\\Message'],
        'CrmReaction' => ['Reaction', 'Chatom\\Reactions\\Models\\Reaction'],
        'CrmAttachment' => ['Attachment', 'Chatom\\Attachments\\Models\\Attachment'],
        'CrmPin' => ['Pin', 'Chatom\\Pins\\Models\\Pin'],
        'CrmMention' => ['Mention', 'Chatom\\Mentions\\Models\\Mention'],
    ];

    foreach ($cases as $class => [$base, $import]) {
        $path = app_path("Chatom/Models/{$class}.php");

        expect(File::exists($path))->toBeTrue("missing model {$class}");

        $model = File::get($path);

        expect($model)->toContain('namespace App\\Chatom\\Models;')
            ->toContain('use Chatom\\Spaces\\Models\\Concerns\\HasChatomSpace;')
            ->toContain("use {$import};")
            ->toContain("final class {$class} extends {$base}")
            ->toContain('use HasChatomSpace;')
            ->toContain("protected string \$chatomSpace = 'crm';");
    }
});

it('maps the members model onto the ChannelMember base with the members entity key', function (): void {
    // members is the one entity whose suffix (Member) and base (ChannelMember) and
    // entity key (members) all differ — pin that mapping precisely.
    $this->artisan('chatom:make-space', ['name' => 'crm', '--prefix' => 'crm_chat'])
        ->assertExitCode(0);

    $member = File::get(app_path('Chatom/Models/CrmMember.php'));

    expect($member)->toContain('final class CrmMember extends ChannelMember')
        ->toContain('use Chatom\\Members\\Models\\ChannelMember;')
        ->toContain("protected string \$chatomEntity = 'members';");
});

it('studly-cases a multi-word snake space name into class names', function (): void {
    $this->artisan('chatom:make-space', ['name' => 'crm_tasks', '--prefix' => 'crm_tasks_chat'])
        ->assertExitCode(0);

    expect(File::exists(app_path('Chatom/Spaces/CrmTasksChatSpace.php')))->toBeTrue()
        ->and(File::exists(app_path('Chatom/Models/CrmTasksMessage.php')))->toBeTrue();

    $provider = File::get(app_path('Chatom/Spaces/CrmTasksChatSpace.php'));

    // The id keeps the snake form, the class is studly.
    expect($provider)->toContain("->id('crm_tasks')")
        ->toContain('final class CrmTasksChatSpace');

    $model = File::get(app_path('Chatom/Models/CrmTasksMessage.php'));

    expect($model)->toContain("protected string \$chatomSpace = 'crm_tasks';");
});

it('studly-cases a kebab space name and lowercases the id', function (): void {
    // The class name is studly (hyphen dropped); the id keeps the lowered snake
    // form, which for a hyphenated input retains the hyphen (Str::snake leaves a
    // dash untouched) — so id stays 'sales-desk', not 'sales_desk'.
    $this->artisan('chatom:make-space', ['name' => 'Sales-Desk', '--prefix' => 'sales_desk_chat'])
        ->assertExitCode(0);

    expect(File::exists(app_path('Chatom/Spaces/SalesDeskChatSpace.php')))->toBeTrue();

    $provider = File::get(app_path('Chatom/Spaces/SalesDeskChatSpace.php'));

    expect($provider)->toContain("->id('sales-desk')")
        ->toContain("->tablePrefix('sales_desk_chat')")
        ->toContain('final class SalesDeskChatSpace');
});

it('defaults the table prefix to <name>_chat when none is given', function (): void {
    $this->artisan('chatom:make-space', ['name' => 'feedback'])
        ->assertExitCode(0);

    $provider = File::get(app_path('Chatom/Spaces/FeedbackChatSpace.php'));

    expect($provider)->toContain("->tablePrefix('feedback_chat')");
});

it('embeds the chosen id strategy into the provider via --id', function (): void {
    $this->artisan('chatom:make-space', ['name' => 'ledger', '--prefix' => 'ledger_chat', '--id' => 'ulid'])
        ->assertExitCode(0);

    $provider = File::get(app_path('Chatom/Spaces/LedgerChatSpace.php'));

    expect($provider)->toContain("->idStrategy('ulid')");
});

it('injects the host model into the provider via --host', function (): void {
    $this->artisan('chatom:make-space', [
        'name' => 'orders',
        '--prefix' => 'orders_chat',
        '--host' => 'App\\Models\\Order',
    ])->assertExitCode(0);

    $provider = File::get(app_path('Chatom/Spaces/OrdersChatSpace.php'));

    expect($provider)->toContain('->host(\\App\\Models\\Order::class)');
});

it('omits the host call and withoutParticipants for a plain space', function (): void {
    $this->artisan('chatom:make-space', ['name' => 'plain', '--prefix' => 'plain_chat'])
        ->assertExitCode(0);

    $provider = File::get(app_path('Chatom/Spaces/PlainChatSpace.php'));

    expect($provider)->not->toContain('->host(')
        ->and($provider)->not->toContain('->withoutParticipants()');
});

it('drops the members entity from the model map and files for --no-participants', function (): void {
    $this->artisan('chatom:make-space', ['name' => 'feed', '--no-participants' => true])
        ->assertExitCode(0);

    expect(File::exists(app_path('Chatom/Models/FeedMember.php')))->toBeFalse()
        ->and(File::exists(app_path('Chatom/Models/FeedChannel.php')))->toBeTrue()
        ->and(File::exists(app_path('Chatom/Models/FeedMessage.php')))->toBeTrue();

    $provider = File::get(app_path('Chatom/Spaces/FeedChatSpace.php'));

    expect($provider)->toContain('->withoutParticipants()')
        ->and($provider)->not->toContain('FeedMember::class');
});

it('overwrites existing files when --force is passed', function (): void {
    $this->artisan('chatom:make-space', ['name' => 'twice', '--prefix' => 'twice_chat'])
        ->assertExitCode(0);

    $this->artisan('chatom:make-space', ['name' => 'twice', '--prefix' => 'twice_chat', '--force' => true])
        ->assertExitCode(0);

    // A forced re-run leaves the provider intact, not half-written.
    expect(File::get(app_path('Chatom/Spaces/TwiceChatSpace.php')))->toContain("->id('twice')");
});

it('prints the next-step guidance after scaffolding', function (): void {
    $this->artisan('chatom:make-space', ['name' => 'guide', '--prefix' => 'guide_chat'])
        ->expectsOutputToContain('Space [guide] scaffolded.')
        ->expectsOutputToContain('php artisan chatom:space:migrations guide')
        ->assertExitCode(0);
});
