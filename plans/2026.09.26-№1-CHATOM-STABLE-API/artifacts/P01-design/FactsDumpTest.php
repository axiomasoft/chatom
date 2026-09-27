<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

it('dumps facts', function (): void {
    $root = realpath(__DIR__.'/../../../');
    $pkgOf = function (?string $file) use ($root): string {
        if ($file === null) return '-';
        return preg_match('#/packages/([a-z]+)/#', $file, $m) ? $m[1] : 'other';
    };
    $routes = [];
    foreach (Route::getRoutes() as $r) {
        $action = $r->getActionName();
        $file = null;
        if (str_contains($action, '@')) { [$c] = explode('@', $action); if (class_exists($c)) $file = (new ReflectionClass($c))->getFileName(); }
        elseif (class_exists($action)) { $file = (new ReflectionClass($action))->getFileName(); }
        $routes[] = [implode('|', array_diff($r->methods(), ['HEAD'])), $r->uri(), $r->getName(), $pkgOf($file), $action];
    }
    $events = [];
    foreach (\Chatom\Events\EventFamilyRegistry::all() as $k => $fam) { $events[] = is_object($fam) ? (array) $fam : [$k => $fam]; }
    $commands = [];
    foreach (Artisan::all() as $name => $cmd) { if (str_starts_with($name, 'chatom')) $commands[] = [$name, $pkgOf((new ReflectionClass($cmd))->getFileName())]; }
    $tags = [];
    foreach (ServiceProvider::publishableGroups() as $g) { if (str_contains($g, 'chatom') || str_contains($g, 'forum') || str_contains($g, 'voice') || str_contains($g, 'poll')) $tags[] = $g; }
    $tables = [];
    $before = Schema::getTableListing();
    foreach (['core','attachments','delivery','poll','forum','voice','presence','search','push'] as $p) {
        $dir = $root."/packages/$p/database/migrations";
        if (!is_dir($dir)) { $tables[$p] = []; continue; }
        Artisan::call('migrate', ['--path' => $dir, '--realpath' => true, '--force' => true]);
        $now = Schema::getTableListing();
        $tables[$p] = array_values(array_diff($now, $before));
        $before = $now;
    }
    file_put_contents($root.'/facts.json', json_encode(compact('routes','events','commands','tags','tables'), JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
    expect(true)->toBeTrue();
});
