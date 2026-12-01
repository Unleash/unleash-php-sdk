<?php

namespace Unleash\Client\Event;

use Unleash\Client\Exception\InvalidValueException;

final class MetricsBucketDeserializationFailedEvent extends AbstractEvent
{
    public function __construct(
        private readonly InvalidValueException $exception,
        private readonly string $serializedBucket,
    ) {
    }

    public function getException(): InvalidValueException
    {
        return $this->exception;
    }

    public function getSerializedBucket(): string
    {
        return $this->serializedBucket;
    }
}
