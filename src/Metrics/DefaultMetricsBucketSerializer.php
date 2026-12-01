<?php

namespace Unleash\Client\Metrics;

use DateTimeImmutable;
use Override;
use Unleash\Client\DTO\DefaultFeature;
use Unleash\Client\DTO\DefaultVariant;
use Unleash\Client\Exception\InvalidValueException;

/**
 * Format: `<start>;<entry>,<entry>,...;<end or ~>`, where each entry is
 * `<feature>:<1|0>:<variant or ~>:<count>`. Entries without a count were written by
 * earlier versions and represent a single evaluation.
 */
final readonly class DefaultMetricsBucketSerializer implements MetricsBucketSerializer
{
    private const NO_VARIANT = '~';

    #[Override]
    public function serialize(MetricsBucket $bucket): string
    {
        $counts = [];
        foreach ($bucket->getToggles() as $toggle) {
            $entry = $toggle->getFeature()->getName();
            $entry .= $toggle->isSuccess() ? ':1:' : ':0:';
            $entry .= $toggle->getVariant()?->getName() ?? self::NO_VARIANT;
            $counts[$entry] ??= 0;
            ++$counts[$entry];
        }

        $entries = [];
        foreach ($counts as $entry => $count) {
            $entries[] = "{$entry}:{$count}";
        }

        return $bucket->getStartDate()->getTimestamp()
            . ';' . implode(',', $entries)
            . ';' . ($bucket->getEndDate()?->getTimestamp() ?? '~');
    }

    /**
     * @throws InvalidValueException if the value isn't a serialized metrics bucket
     */
    #[Override]
    public function deserialize(string $serialized): MetricsBucket
    {
        $parts = explode(';', $serialized);
        if (count($parts) !== 3) {
            throw new InvalidValueException(sprintf(
                "Invalid metrics bucket: expected 3 ';'-separated parts, got %d",
                count($parts),
            ));
        }

        [$startTimestamp, $serializedEntries, $endTimestamp] = $parts;
        if (!ctype_digit($startTimestamp)) {
            throw new InvalidValueException("Invalid metrics bucket: start '{$startTimestamp}' is not a timestamp");
        }
        if ($endTimestamp !== '~' && !ctype_digit($endTimestamp)) {
            throw new InvalidValueException("Invalid metrics bucket: end '{$endTimestamp}' is not a timestamp");
        }

        $bucket = new MetricsBucket(
            (new DateTimeImmutable())->setTimestamp((int) $startTimestamp),
            $endTimestamp === '~' ? null : (new DateTimeImmutable())->setTimestamp((int) $endTimestamp),
        );

        if ($serializedEntries === '') {
            return $bucket;
        }

        foreach (explode(',', $serializedEntries) as $entry) {
            $this->addEntry($bucket, $entry);
        }

        return $bucket;
    }

    private function addEntry(MetricsBucket $bucket, string $entry): void
    {
        $fields = explode(':', $entry);
        if (count($fields) === 3) {
            $fields[] = '1';
        }
        if (count($fields) !== 4) {
            throw new InvalidValueException("Invalid metrics bucket entry '{$entry}': expected 3 or 4 ':'-separated fields");
        }

        [$featureName, $success, $variantName, $count] = $fields;
        if ($success !== '1' && $success !== '0') {
            throw new InvalidValueException("Invalid metrics bucket entry '{$entry}': outcome must be 1 or 0");
        }
        if (!ctype_digit($count) || (int) $count < 1) {
            throw new InvalidValueException("Invalid metrics bucket entry '{$entry}': count must be a positive integer");
        }

        $feature = new DefaultFeature(name: $featureName, enabled: true, strategies: []);
        $variant = $variantName === self::NO_VARIANT ? null : new DefaultVariant($variantName, true);

        for ($i = 0; $i < (int) $count; ++$i) {
            $bucket->addToggle(new MetricsBucketToggle(
                feature: $feature,
                success: $success === '1',
                variant: $variant,
            ));
        }
    }
}
