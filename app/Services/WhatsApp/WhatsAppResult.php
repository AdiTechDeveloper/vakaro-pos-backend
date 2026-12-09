<?php

namespace App\Services\WhatsApp;

/** Outcome of one send attempt. */
final class WhatsAppResult
{
    public function __construct(
        public readonly bool $success,
        public readonly ?string $messageId = null,
        public readonly ?string $error = null,
        public readonly string $provider = 'unknown',
        public readonly array $raw = [],
    ) {}

    public static function ok(string $provider, ?string $messageId = null, array $raw = []): self
    {
        return new self(true, $messageId, null, $provider, $raw);
    }

    public static function fail(string $provider, string $error, array $raw = []): self
    {
        return new self(false, null, mb_substr($error, 0, 1000), $provider, $raw);
    }
}