<?php

namespace App\Services\Payments\Adesk;

use RuntimeException;

final class AdeskException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $retryable = true, int $code = 0)
    {
        parent::__construct($message, $code);
    }
}
