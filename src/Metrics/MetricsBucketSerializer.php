<?php

namespace Unleash\Client\Metrics;

use Unleash\Client\Exception\InvalidValueException;

interface MetricsBucketSerializer
{
    public function serialize(MetricsBucket $bucket): string;

    /**
     * @throws InvalidValueException if the value can't be read; the metrics handler then discards it
     */
    public function deserialize(string $serialized): MetricsBucket;
}
