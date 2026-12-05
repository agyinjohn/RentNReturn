<?php

declare(strict_types=1);

namespace App\Disputes;

/** A dispute action was refused for a reason that is safe to show to the user. */
final class DisputeException extends \RuntimeException
{
}
