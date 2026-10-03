<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Schema\Steps\V2;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/** Fail closed: old private grants are discarded, never translated to profiles. */
final class ReplacePrivateNetworkFlag implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->alter('webhook_endpoints', static function (Blueprint $table): void {
            $table->string('egress_profile', 64)->nullable();
            $table->dropColumn('allow_private_network');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->alter('webhook_endpoints', static function (Blueprint $table): void {
            $table->boolean('allow_private_network')->default(false);
            $table->dropColumn('egress_profile');
        });
    }
}
