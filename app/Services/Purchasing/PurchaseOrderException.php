<?php

namespace App\Services\Purchasing;

use RuntimeException;

/**
 * A purchase order action that is not allowed right now. The message is safe to show.
 */
class PurchaseOrderException extends RuntimeException {}
