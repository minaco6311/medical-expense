<?php

namespace App\Services\Auth;

/** 検証済みの Google アカウント情報。 */
final readonly class GoogleIdentity
{
    public function __construct(
        public string $subject,
        public string $email,
        public string $name,
    ) {
    }
}
