<?php

namespace App\Exceptions;

final class ReceiptDeliveryException extends DomainException
{
    public static function alreadyDelivered(): self
    {
        return new self(
            'Receipt delivery has already been confirmed and cannot be retried.',
            'RECEIPT_ALREADY_DELIVERED',
            409
        );
    }

    public static function deliveryInProgress(): self
    {
        return new self(
            'Receipt delivery is currently being processed by an active worker lease.',
            'RECEIPT_DELIVERY_IN_PROGRESS',
            409
        );
    }

    public static function externalPermanentFailure(string $message, int $httpStatus = 422): self
    {
        return new self(
            $message,
            'EXTERNAL_RECEIPT_PERMANENT_FAILURE',
            $httpStatus
        );
    }

    public static function externalTransientFailure(string $message, int $httpStatus = 503): self
    {
        return new self(
            $message,
            'EXTERNAL_RECEIPT_TRANSIENT_FAILURE',
            $httpStatus
        );
    }
}
