<?php

declare(strict_types=1);

namespace App\Application;

use RuntimeException;

final class ValidationException extends RuntimeException
{
    /**
     * @param list<array{field: string, message: string}> $errors
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('The request contains invalid fields.');
    }
}
