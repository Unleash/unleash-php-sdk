<?php

namespace Unleash\Client\Metrics;

use DateTimeImmutable;
use Override;
use Unleash\Client\Configuration\UnleashConfiguration;
use Unleash\Client\DTO\Feature;
use Unleash\Client\DTO\Variant;
use Unleash\Client\Enum\CacheKey;
use Unleash\Client\Event\MetricsBucketDeserializationFailedEvent;
use Unleash\Client\Event\UnleashEvents;
use Unleash\Client\Exception\InvalidValueException;

final readonly class DefaultMetricsHandler implements MetricsHandler
{
    public function __construct(
        private MetricsSender $metricsSender,
        private UnleashConfiguration $configuration
    ) {
    }

    #[Override]
    public function handleMetrics(Feature $feature, bool $successful, ?Variant $variant = null): void
    {
        if (!$this->configuration->isMetricsEnabled()) {
            return;
        }

        $bucket = $this->getOrCreateBucket();
        $bucket->addToggle(new MetricsBucketToggle($feature, $successful, $variant));
        if ($this->shouldSend($bucket)) {
            $this->send($bucket);
        } else {
            $this->store($bucket);
        }
    }

    private function getOrCreateBucket(): MetricsBucket
    {
        $cache = $this->configuration->getMetricsCache();

        $bucket = null;
        if ($cache->has(CacheKey::METRICS_BUCKET)) {
            $bucket = $cache->get(CacheKey::METRICS_BUCKET);
            if (is_string($bucket)) {
                $bucket = $this->deserialize($bucket);
            }
            assert($bucket instanceof MetricsBucket || $bucket === null);
        }

        $bucket ??= new MetricsBucket(new DateTimeImmutable());

        return $bucket;
    }

    private function deserialize(string $serialized): ?MetricsBucket
    {
        try {
            return $this->configuration->getMetricsBucketSerializer()->deserialize($serialized);
        } catch (InvalidValueException $exception) {
            $this->configuration->getEventDispatcher()->dispatch(
                new MetricsBucketDeserializationFailedEvent($exception, $serialized),
                UnleashEvents::METRICS_BUCKET_DESERIALIZATION_FAILED,
            );

            return null;
        }
    }

    private function shouldSend(MetricsBucket $bucket): bool
    {
        $bucketStartDate = $bucket->getStartDate();
        $nowMilliseconds = (int) (microtime(true) * 1000);
        $startDateMilliseconds = (int) (
            ($bucketStartDate->getTimestamp() + (int) $bucketStartDate->format('v') / 1000) * 1_000
        );
        $diff = $nowMilliseconds - $startDateMilliseconds;

        return $diff >= $this->configuration->getMetricsInterval();
    }

    private function send(MetricsBucket $bucket): void
    {
        $bucket->setEndDate(new DateTimeImmutable());
        $this->metricsSender->sendMetrics($bucket);
        $cache = $this->configuration->getMetricsCache();
        if ($cache->has(CacheKey::METRICS_BUCKET)) {
            $cache->delete(CacheKey::METRICS_BUCKET);
        }
    }

    private function store(MetricsBucket $bucket): void
    {
        $cache = $this->configuration->getMetricsCache();
        $cache->set(CacheKey::METRICS_BUCKET, $this->configuration->getMetricsBucketSerializer()->serialize($bucket));
    }
}
