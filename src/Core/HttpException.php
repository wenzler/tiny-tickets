<?php

declare(strict_types=1);

namespace TinyTickets\Core;

use RuntimeException;
use TinyTickets\Support\ValidationFieldErrors;

/**
 * An expected API error. The application turns it into a JSON error envelope
 * with an HTTP status, a stable machine-readable code and optional details.
 */
final class HttpException extends RuntimeException
{
    /** @param array<string, string> $headers extra response headers, e.g. WWW-Authenticate */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($message, $status);
    }

    public static function badRequest(string $message, string $code = 'bad_request', array $details = []): self
    {
        return new self(400, $code, $message, $details);
    }

    public static function unauthorized(string $message = 'Authentication is required.', string $code = 'unauthenticated'): self
    {
        return new self(401, $code, $message);
    }

    public static function forbidden(string $message = 'You do not have permission to perform this action.', string $code = 'forbidden'): self
    {
        return new self(403, $code, $message);
    }

    public static function notFound(string $message = 'The requested resource was not found.', string $code = 'not_found'): self
    {
        return new self(404, $code, $message);
    }

    public static function conflict(string $message, string $code = 'conflict', array $details = []): self
    {
        return new self(409, $code, $message, $details);
    }

    public static function validation(array $fields, string $message = 'Please correct the highlighted fields.'): self
    {
        $fieldErrors = ValidationFieldErrors::describeFields($fields);
        $details = ['fields' => $fields];
        if ($fieldErrors !== []) {
            $details['fieldErrors'] = $fieldErrors;
        }
        return new self(422, 'validation_failed', $message, $details);
    }

    public static function tooMany(string $message = 'Too many attempts. Please try again later.', string $code = 'too_many_requests'): self
    {
        return new self(429, $code, $message);
    }
}
