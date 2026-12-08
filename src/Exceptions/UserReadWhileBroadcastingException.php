<?php

declare(strict_types=1);

namespace Webong\Cogent\Exceptions;

use LogicException;

final class UserReadWhileBroadcastingException extends LogicException
{
    public function __construct(public readonly string $source)
    {
        parent::__construct(sprintf(
            'A resource read the request user while [%s] rendered its broadcast payload. Broadcasts render as a guest; '
            .'add #[RenderAs(user: \'path\')] to render as a user, or #[RenderAs] to keep the guest explicitly.',
            $source,
        ));
    }
}
