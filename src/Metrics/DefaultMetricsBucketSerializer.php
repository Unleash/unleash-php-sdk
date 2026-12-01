<?php

namespace Unleash\Client\Metrics;

use DateTimeImmutable;
use Override;
use Unleash\Client\DTO\DefaultFeature;
use Unleash\Client\DTO\DefaultVariant;

final readonly class DefaultMetricsBucketSerializer implements MetricsBucketSerializer
{
    /**
     * Upper bound on the total number of records expanded from one serialized bucket.
     */
    public const DEFAULT_MAX_EVALUATIONS = 500_000;

    /**
     * Entries written before counts were added have no count and represent a single evaluation.
     */
    private const IMPLIED_COUNT = 1;

    public function __construct(
        private int $maxEvaluations = self::DEFAULT_MAX_EVALUATIONS,
    ) {
    }

    #[Override]
    public function serialize(MetricsBucket $bucket): string
    {
        $counts = [];
        foreach ($bucket->getToggles() as $toggle) {
            $variantName = $toggle->getVariant()?->getName() ?? '~';
            $entry = "{$toggle->getFeature()->getName()}:";
            $entry .= $toggle->isSuccess() ? '1' : '0';
            $entry .= ":{$variantName}";
            $counts[$entry] ??= 0;
            ++$counts[$entry];
        }

        $serialized = $bucket->getStartDate()->getTimestamp() . ';';
        if (!count($counts)) {
            $serialized .= ';';
        }
        foreach ($counts as $entry => $count) {
            $serialized .= "{$entry}:{$count},";
        }
        $serialized = substr($serialized, 0, -1);
        $serialized .= ';';
        $serialized .= $bucket->getEndDate()?->getTimestamp() ?? '~';

        return $serialized;
    }

    #[Override]
    public function deserialize(string $serialized): MetricsBucket
    {
        return $this->parse($serialized) ?? new MetricsBucket(new DateTimeImmutable());
    }

    /**
     * Returns null if the interval boundaries can't be read.
     */
    private function parse(string $serialized): ?MetricsBucket
    {
        $parts = explode(';', $serialized);
        if (count($parts) !== 3) {
            return null;
        }

        [$startTimestamp, $serializedToggles, $endTimestamp] = $parts;
        if (!ctype_digit($startTimestamp) || ($endTimestamp !== '~' && !ctype_digit($endTimestamp))) {
            return null;
        }

        $bucket = new MetricsBucket(
            (new DateTimeImmutable())->setTimestamp((int) $startTimestamp),
            $endTimestamp === '~' ? null : (new DateTimeImmutable())->setTimestamp((int) $endTimestamp),
        );

        $evaluations = 0;
        $entries = array_filter(explode(',', $serializedToggles), static fn (string $entry): bool => $entry !== '');
        foreach ($entries as $serializedToggle) {
            $fields = explode(':', $serializedToggle);
            if (count($fields) < 3) {
                continue;
            }

            $count = isset($fields[3]) && ctype_digit($fields[3]) ? (int) $fields[3] : self::IMPLIED_COUNT;

            if ($evaluations + $count > $this->maxEvaluations) {
                continue;
            }

            $evaluations += $count;
            $this->addToggles($bucket, $fields[0], $fields[1] === '1', $fields[2], $count);
        }

        return $bucket;
    }

    private function addToggles(
        MetricsBucket $bucket,
        string $featureName,
        bool $success,
        string $variantName,
        int $count,
    ): void {
        $feature = new DefaultFeature(name: $featureName, enabled: true, strategies: []);
        $variant = $variantName === '~' ? null : new DefaultVariant($variantName, true);

        for ($i = 0; $i < $count; ++$i) {
            $bucket->addToggle(new MetricsBucketToggle(
                feature: $feature,
                success: $success,
                variant: $variant,
            ));
        }
    }
}
