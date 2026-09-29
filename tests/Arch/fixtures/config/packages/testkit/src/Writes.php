<?php
namespace Demo;
final class Writes {
    public function allowed($app): void { config()->set('database.default', 'testing'); $app['config']->set('app.key', 'test'); }
    public function read(): mixed { return config('database.default'); }
    public function product(): void { config()->set('chatom.messages.max_length', 0); }
}
