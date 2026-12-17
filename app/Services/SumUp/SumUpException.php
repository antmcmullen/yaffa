<?php

namespace App\Services\SumUp;

use RuntimeException;

/**
 * A SumUp API call failed. The message is safe to show the user: it never contains the API key.
 */
class SumUpException extends RuntimeException
{
}
