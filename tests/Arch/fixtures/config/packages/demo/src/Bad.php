<?php
namespace Demo;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Config;
final class Bad {
    public function __construct(private Repository $config) {}
    public function a(): mixed { return config('chatom.route.prefix'); }
    public function b(): mixed { return Config::get('chatom.route'); }
    public function c($app): mixed { return $app['config']->get('chatom'); }
    public function d(): mixed { return app('config')->get('chatom'); }
}
