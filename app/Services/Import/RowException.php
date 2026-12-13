<?php

namespace App\Services\Import;

use RuntimeException;

class RowException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?string $column = null,
    ) {
        parent::__construct($message);
    }
}
