<?php

declare(strict_types=1);

namespace Webong\Cogent\Http\Migrate;

/**
 * A change introduced after an older API version.
 */
abstract class Migration
{
    public function up(Payload $payload): void
    {
    }

    public function down(Payload $payload): void
    {
    }
}
