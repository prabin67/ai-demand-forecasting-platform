<?php

namespace App\Services\Forecasting\Methods;

use RuntimeException;

/**
 * A method cannot forecast this series. Expected and harmless: the method is skipped.
 */
class MethodUnavailable extends RuntimeException
{
}