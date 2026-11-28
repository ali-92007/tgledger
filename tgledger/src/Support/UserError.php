<?php
declare(strict_types=1);

namespace App\Support;

/** An error whose message is safe and meant to be shown to the user. */
final class UserError extends \RuntimeException
{
}
