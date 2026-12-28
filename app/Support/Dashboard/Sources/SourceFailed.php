<?php

namespace App\Support\Dashboard\Sources;

use RuntimeException;

/**
 * An outside service did not give its figures. The message is plain words for the dashboard; $detail is what the service itself said, for `dashboard:check`
 * and the log. Neither may ever hold a key or a token.
 */
final class SourceFailed extends RuntimeException
{
    public function __construct(string $message, public readonly string $detail = '')
    {
        parent::__construct($message);
    }
}
