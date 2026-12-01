<?php

namespace Unleash\Client\Tests\Metrics;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Unleash\Client\DTO\DefaultFeature;
use Unleash\Client\DTO\DefaultVariant;
use Unleash\Client\Exception\InvalidValueException;
use Unleash\Client\Metrics\DefaultMetricsBucketSerializer;
use Unleash\Client\Metrics\MetricsBucket;
use Unleash\Client\Metrics\MetricsBucketToggle;

final class DefaultMetricsBucketSerializerTest extends TestCase
{
    /**
     * @dataProvider serializeDeserializeData
     */
    public function testSerializeDeserialize(MetricsBucket $bucket)
    {
        $instance = new DefaultMetricsBucketSerializer();
        $deserialized = $instance->deserialize($instance->serialize($bucket));

        self::assertSame($bucket->jsonSerialize(), $deserialized->jsonSerialize());
    }

    public function serializeDeserializeData(): iterable
    {
        yield [new MetricsBucket(new DateTimeImmutable(), new DateTimeImmutable('+5 seconds'))];
        yield [
            (new MetricsBucket(new DateTimeImmutable(), new DateTimeImmutable('+5 seconds')))
                ->addToggle(new MetricsBucketToggle(new DefaultFeature('test', true, []), true)),
        ];
        yield [
            (new MetricsBucket(new DateTimeImmutable(), new DateTimeImmutable('+5 seconds')))
                ->addToggle(new MetricsBucketToggle(new DefaultFeature('test', true, []), true))
                ->addToggle(new MetricsBucketToggle(new DefaultFeature('test', true, []), true))
                ->addToggle(new MetricsBucketToggle(new DefaultFeature('test', true, []), true))
                ->addToggle(new MetricsBucketToggle(new DefaultFeature('test', true, []), false))
                ->addToggle(new MetricsBucketToggle(new DefaultFeature('test', true, []), false))
                ->addToggle(new MetricsBucketToggle(new DefaultFeature('test', true, []), false)),
        ];
        yield [
            (new MetricsBucket(new DateTimeImmutable(), new DateTimeImmutable('+5 seconds')))
                ->addToggle(new MetricsBucketToggle(
                    new DefaultFeature('test', true, []),
                    true,
                    new DefaultVariant('test1', true)
                ))
                ->addToggle(new MetricsBucketToggle(
                    new DefaultFeature('test', true, []),
                    false,
                    new DefaultVariant('test1', true)
                ))
                ->addToggle(new MetricsBucketToggle(
                    new DefaultFeature('test', true, []),
                    true,
                    new DefaultVariant('test1', true)
                ))
                ->addToggle(new MetricsBucketToggle(
                    new DefaultFeature('test', true, []),
                    true
                ))
                ->addToggle(new MetricsBucketToggle(
                    new DefaultFeature('test', true, []),
                    true,
                    new DefaultVariant('test2', true)
                ))
                ->addToggle(new MetricsBucketToggle(
                    new DefaultFeature('test', true, []),
                    true,
                    new DefaultVariant('test3', true)
                )),
        ];
        yield [
            (new MetricsBucket(new DateTimeImmutable(), new DateTimeImmutable('+5 seconds')))
                ->addToggle(new MetricsBucketToggle(
                    new DefaultFeature('test', true, []),
                    true,
                    new DefaultVariant('test1', true)
                )),
        ];
        // several features, only some of them with variants
        yield [
            (new MetricsBucket(new DateTimeImmutable(), new DateTimeImmutable('+5 seconds')))
                ->addToggle(new MetricsBucketToggle(
                    new DefaultFeature('featureA', true, []),
                    true,
                    new DefaultVariant('variantA', true)
                ))
                ->addToggle(new MetricsBucketToggle(new DefaultFeature('featureA', true, []), false))
                ->addToggle(new MetricsBucketToggle(new DefaultFeature('featureB', true, []), true)),
        ];
    }

    public function testSerializedSizeDoesNotGrowWithEvaluationCount()
    {
        $instance = new DefaultMetricsBucketSerializer();

        $tenEvaluations = $this->bucketWithRepeatedEvaluations(10);
        $tenThousandEvaluations = $this->bucketWithRepeatedEvaluations(10000);

        // only the count itself gets longer, by 3 digits
        self::assertSame(
            strlen($instance->serialize($tenEvaluations)) + 3,
            strlen($instance->serialize($tenThousandEvaluations))
        );
    }

    /**
     * Entries without a count (written by previous versions) mean one evaluation.
     *
     * @dataProvider previousFormatData
     */
    public function testDeserializePreviousFormat(string $serialized, ?int $endTimestamp, array $expectedToggles)
    {
        $instance = new DefaultMetricsBucketSerializer();

        $bucket = $instance->deserialize($serialized);
        $bucket->setEndDate(new DateTimeImmutable('@1700000060'));

        self::assertSame(1700000000, $bucket->getStartDate()->getTimestamp());
        self::assertSame($endTimestamp, $bucket->getEndDate()->getTimestamp());
        self::assertSame($expectedToggles, $bucket->jsonSerialize()['toggles']);
    }

    public function previousFormatData(): iterable
    {
        yield ['1700000000;;~', 1700000060, []];
        yield ['1700000000;;1700000030', 1700000060, []];
        yield [
            '1700000000;test:1:~,test:1:~,test:0:~;1700000030',
            1700000060,
            ['test' => ['yes' => 2, 'no' => 1]],
        ];
        yield [
            '1700000000;test:1:variantA,test:0:variantA,test:1:~;~',
            1700000060,
            ['test' => ['yes' => 2, 'no' => 1, 'variants' => ['variantA' => 2]]],
        ];
    }

    public function testSerializeKeepsTheShapeOfThePreviousFormat()
    {
        $instance = new DefaultMetricsBucketSerializer();

        $bucket = $this->bucketWithRepeatedEvaluations(3);
        $bucket->addToggle(new MetricsBucketToggle(new DefaultFeature('other', true, []), false));

        self::assertSame('1700000000;test:1:variant:3,other:0:~:1;~', $instance->serialize($bucket));

        $bucket->setEndDate(new DateTimeImmutable('@1700000060'));
        self::assertSame(
            '1700000000;test:1:variant:3,other:0:~:1;1700000060',
            $instance->serialize($bucket)
        );
    }

    public function testSerializeWritesOneEntryPerOutcomeAndVariantCombination()
    {
        $instance = new DefaultMetricsBucketSerializer();

        $bucket = new MetricsBucket(new DateTimeImmutable('@1700000000'), new DateTimeImmutable('@1700000060'));
        foreach ([['blue', 300], ['green', 100]] as [$variantName, $evaluations]) {
            for ($i = 0; $i < $evaluations; ++$i) {
                $bucket->addToggle(new MetricsBucketToggle(
                    new DefaultFeature('flag', true, []),
                    true,
                    new DefaultVariant($variantName, true)
                ));
            }
        }
        for ($i = 0; $i < 100; ++$i) {
            $bucket->addToggle(new MetricsBucketToggle(new DefaultFeature('flag', true, []), false));
        }

        self::assertSame(
            '1700000000;flag:1:blue:300,flag:1:green:100,flag:0:~:100;1700000060',
            $instance->serialize($bucket)
        );
        self::assertSame(
            ['flag' => ['yes' => 400, 'no' => 100, 'variants' => ['blue' => 300, 'green' => 100]]],
            $bucket->jsonSerialize()['toggles']
        );
    }

    /**
     * Unleash only allows URL-friendly names, but bootstrapped names aren't validated.
     *
     * @dataProvider namesNeedingEscapingData
     */
    public function testSerializeDeserializeNamesNeedingEscaping(string $featureName, string $variantName)
    {
        $instance = new DefaultMetricsBucketSerializer();

        $bucket = new MetricsBucket(new DateTimeImmutable('@1700000000'));
        for ($i = 0; $i < 3; ++$i) {
            $bucket->addToggle(new MetricsBucketToggle(
                new DefaultFeature($featureName, true, []),
                true,
                new DefaultVariant($variantName, true)
            ));
        }

        $deserialized = $instance->deserialize($instance->serialize($bucket));

        self::assertCount(3, $deserialized->getToggles());
        self::assertSame($featureName, $deserialized->getToggles()[0]->getFeature()->getName());
        self::assertSame($variantName, $deserialized->getToggles()[0]->getVariant()->getName());
    }

    public function namesNeedingEscapingData(): iterable
    {
        yield ['we:ird', 'a:b'];
        yield ['a,b;c', 'd;e,f'];
        yield ['100%', '%3A'];
        yield ['~', '~'];
        yield ['~', '%7E'];
    }

    public function testSerializeEscapesOnlyWhatItMustSoValidNamesAreUnchanged()
    {
        $instance = new DefaultMetricsBucketSerializer();

        $bucket = new MetricsBucket(new DateTimeImmutable('@1700000000'));
        $bucket->addToggle(new MetricsBucketToggle(
            new DefaultFeature("a-Z_0.9!~*'()", true, []),
            true,
            new DefaultVariant("v-Z_0.9!~*'()", true)
        ));

        self::assertSame("1700000000;a-Z_0.9!~*'():1:v-Z_0.9!~*'():1;~", $instance->serialize($bucket));
    }

    public function testSerializeDeserializePreservesCountsAndInterval()
    {
        $instance = new DefaultMetricsBucketSerializer();

        $bucket = new MetricsBucket(new DateTimeImmutable('@1700000000'));
        for ($i = 0; $i < 7; ++$i) {
            $bucket->addToggle(new MetricsBucketToggle(
                new DefaultFeature('featureA', true, []),
                true,
                new DefaultVariant($i < 5 ? 'variantA' : 'variantB', true)
            ));
        }
        for ($i = 0; $i < 3; ++$i) {
            $bucket->addToggle(new MetricsBucketToggle(new DefaultFeature('featureA', true, []), false));
        }
        $bucket->addToggle(new MetricsBucketToggle(new DefaultFeature('featureB', true, []), true));

        $deserialized = $instance->deserialize($instance->serialize($bucket));
        $deserialized->setEndDate(new DateTimeImmutable('@1700000060'));
        $bucket->setEndDate(new DateTimeImmutable('@1700000060'));

        self::assertSame(1700000000, $deserialized->getStartDate()->getTimestamp());
        self::assertSame($bucket->jsonSerialize(), $deserialized->jsonSerialize());
        self::assertCount(11, $deserialized->getToggles());
    }

    public function testSerializeDeserializePreservesEndDate()
    {
        $instance = new DefaultMetricsBucketSerializer();

        $bucket = new MetricsBucket(new DateTimeImmutable('@1700000000'), new DateTimeImmutable('@1700000060'));
        $deserialized = $instance->deserialize($instance->serialize($bucket));

        self::assertSame(1700000060, $deserialized->getEndDate()->getTimestamp());
    }

    /**
     * @dataProvider invalidData
     */
    public function testDeserializeInvalidValueThrows(string $serialized, string $expectedMessage)
    {
        $instance = new DefaultMetricsBucketSerializer();

        $this->expectException(InvalidValueException::class);
        $this->expectExceptionMessage($expectedMessage);
        $instance->deserialize($serialized);
    }

    public function invalidData(): iterable
    {
        yield ['', "expected 3 ';'-separated parts, got 1"];
        yield ['{"start":"2023-11-14T22:13:20+00:00"}', "expected 3 ';'-separated parts, got 1"];
        yield ['1700000000;test:1:~:1', "expected 3 ';'-separated parts, got 2"];
        yield ['1700000000;test:1:~:1;1700000060;extra', "expected 3 ';'-separated parts, got 4"];
        yield ['not-a-timestamp;;~', "start 'not-a-timestamp' is not a timestamp"];
        yield ['1700000000;;not-a-timestamp', "end 'not-a-timestamp' is not a timestamp"];
        yield ['1700000000;test;~', "entry 'test': expected 3 or 4 ':'-separated fields"];
        yield ['1700000000;test:1;~', "entry 'test:1': expected 3 or 4 ':'-separated fields"];
        yield ['1700000000;test:1:~:1:2;~', "entry 'test:1:~:1:2': expected 3 or 4 ':'-separated fields"];
        yield ['1700000000;real:1:~:1,;~', "entry '': expected 3 or 4 ':'-separated fields"];
        yield ['1700000000;test:yes:~:1;~', "entry 'test:yes:~:1': outcome must be 1 or 0"];
        yield ['1700000000;test:1:~:many;~', "entry 'test:1:~:many': count must be a positive integer"];
        yield ['1700000000;test:1:~:0;~', "entry 'test:1:~:0': count must be a positive integer"];
        yield ['1700000000;test:1:~:-1;~', "entry 'test:1:~:-1': count must be a positive integer"];
    }

    private function bucketWithRepeatedEvaluations(int $evaluations): MetricsBucket
    {
        $bucket = new MetricsBucket(new DateTimeImmutable('@1700000000'));
        for ($i = 0; $i < $evaluations; ++$i) {
            $bucket->addToggle(new MetricsBucketToggle(
                new DefaultFeature('test', true, []),
                true,
                new DefaultVariant('variant', true)
            ));
        }

        return $bucket;
    }
}
