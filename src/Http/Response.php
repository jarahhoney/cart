<?php

declare(strict_types=1);

namespace App\Http;

final readonly class Response
{
    /**
     * @param array<mixed> $body encoded as JSON by the front controller
     * @param array<string, string> $headers
     */
    public function __construct(
        public int $status,
        public array $body,
        public array $headers = [],
    ) {
    }

    /**
     * The one error shape: {"error": {"code", "message", "details"}}.
     *
     * @param list<array{field: string, message: string}> $details
     * @param array<string, string> $headers
     */
    public static function error(int $status, string $code, string $message, array $details = [], array $headers = []): self
    {
        return new self($status, ['error' => ['code' => $code, 'message' => $message, 'details' => $details]], $headers);
    }

    public static function internalError(): self
    {
        return self::error(500, 'internal_error', 'Internal server error.');
    }
}
