<?php

declare(strict_types=1);

use Chatom\Poll\Internal\Schema\PollIntegritySchema;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        (new PollIntegritySchema)->apply();
    }

    public function down(): void
    {
        (new PollIntegritySchema)->revert();
    }
};
