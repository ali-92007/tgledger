<?php
declare(strict_types=1);

namespace App\Api;

/** An error the API turns into a JSON {"error": "..."} with this HTTP status. */
final class ApiException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 400)
    {
        parent::__construct($message);
    }
}
