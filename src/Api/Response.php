<?php
declare(strict_types=1);

namespace App\Api;

final class Response
{
    /** @param array<string,mixed>|list<mixed> $body @param array<string,string> $headers */
    public function __construct(
        public int $status = 200,
        public array $body = [],
        public array $headers = []
    ) {
    }

    public function json(): string
    {
        return (string)json_encode($this->body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
