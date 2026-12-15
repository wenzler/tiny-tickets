<?php

declare(strict_types=1);

namespace TinyTickets\Core;

final class Response
{
    /** @param array<string, string> $headers */
    public function __construct(
        public int $status = 200,
        public array $headers = [],
        public mixed $data = null,
    ) {
    }

    public static function json(mixed $data, int $status = 200, array $headers = []): self
    {
        return new self($status, ['Content-Type' => 'application/json; charset=utf-8'] + $headers, $data);
    }

    public static function noContent(): self
    {
        return new self(204, [], null);
    }

    public function withHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        if ($this->status === 204 || $this->data === null) {
            return;
        }
        if (is_string($this->data)) {
            echo $this->data;
            return;
        }
        echo json_encode($this->data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
