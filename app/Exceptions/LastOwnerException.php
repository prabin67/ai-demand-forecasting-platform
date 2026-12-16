<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised when an action would leave an organization with no Owner.
 */
class LastOwnerException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(
            'You are the only Owner of this organization. Give another person the Owner role first, then you can delete your account.'
        );
    }
}
