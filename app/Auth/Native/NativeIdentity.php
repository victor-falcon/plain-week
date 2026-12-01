<?php

namespace App\Auth\Native;

/**
 * Who a verified ID token says the user is.
 */
final readonly class NativeIdentity
{
    public function __construct(
        public NativeProvider $provider,
        public string $subject,
        public ?string $email,
        public bool $emailVerified,
        public ?string $name,
    ) {}
}
