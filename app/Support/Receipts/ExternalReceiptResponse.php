<?php

namespace App\Support\Receipts;

final readonly class ExternalReceiptResponse
{
    public function __construct(
        public bool $accepted,
        public int $httpStatus,
        public ?string $externalReceiptRef = null,
        public bool $deduplicated = false,
        public ?string $errorMessage = null,
    ) {}
}
