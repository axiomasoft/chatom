<?php
namespace Demo;
final class GoodProvider extends \Illuminate\Support\ServiceProvider {
    public function register(): void { $x = config('chatom.route'); }
}
