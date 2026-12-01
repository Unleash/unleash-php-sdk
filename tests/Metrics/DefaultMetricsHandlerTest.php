<?php

namespace Unleash\Client\Tests\Metrics;

use DateTimeImmutable;
use GuzzleHttp\Psr7\HttpFactory;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Unleash\Client\Configuration\UnleashConfiguration;
use Unleash\Client\DTO\DefaultFeature;
use Unleash\Client\Enum\CacheKey;
use Unleash\Client\Event\MetricsBucketDeserializationFailedEvent;
use Unleash\Client\Event\UnleashEvents;
use Unleash\Client\Metrics\DefaultMetricsHandler;
use Unleash\Client\Metrics\DefaultMetricsSender;
use Unleash\Client\Tests\AbstractHttpClientTestCase;
use Unleash\Client\Tests\Traits\FakeCacheImplementationTrait;
use Unleash\Client\Tests\Traits\RealCacheImplementationTrait;

final class DefaultMetricsHandlerTest extends AbstractHttpClientTestCase
{
    use FakeCacheImplementationTrait, RealCacheImplementationTrait {
        FakeCacheImplementationTrait::getCache insteadof RealCacheImplementationTrait;

        RealCacheImplementationTrait::getCache as getRealCache;
    }

    public function testHandleMetrics()
    {
        $configuration = (new UnleashConfiguration('', '', ''))
            ->setMetricsInterval(0)
            ->setCache($this->getCache());
        $instance = new DefaultMetricsHandler(
            new DefaultMetricsSender(
                $this->httpClient,
                new HttpFactory(),
                $configuration
            ),
            $configuration
        );
        $feature = new DefaultFeature('test', true, []);

        $configuration->setMetricsEnabled(false);
        $instance->handleMetrics($feature, true);
        self::assertCount(0, $this->requestHistory);

        $configuration->setMetricsEnabled(true);
        $this->pushResponse([], 3);
        $instance->handleMetrics($feature, true);
        $instance->handleMetrics($feature, true);
        $instance->handleMetrics($feature, true);
        self::assertCount(3, $this->requestHistory);

        $configuration->setCache($this->getRealCache())
            ->setMetricsInterval(3000);
        $this->requestHistory = [];
        $this->pushResponse([]);

        $instance->handleMetrics($feature, true);
        $instance->handleMetrics($feature, true);
        $instance->handleMetrics($feature, true);
        self::assertCount(0, $this->requestHistory);
        sleep(4);
        $instance->handleMetrics($feature, false);
        self::assertCount(1, $this->requestHistory);

        $request = $this->requestHistory[0]['request'];
        assert($request instanceof RequestInterface);
        $body = json_decode($request->getBody()->getContents(), true);
        self::assertArrayHasKey($feature->getName(), $body['bucket']['toggles']);
        self::assertArrayHasKey('yes', $body['bucket']['toggles'][$feature->getName()]);
        self::assertArrayHasKey('no', $body['bucket']['toggles'][$feature->getName()]);
        self::assertEquals(3, $body['bucket']['toggles'][$feature->getName()]['yes']);
        self::assertEquals(1, $body['bucket']['toggles'][$feature->getName()]['no']);
        self::assertEquals('3000', $request->getHeaderLine('Unleash-Interval'));
    }

    public function testUnreadableCachedBucketIsReplacedAndReported()
    {
        $cache = $this->getRealCache();
        $cache->set(CacheKey::METRICS_BUCKET, '1700000000;test:1:~:many;~');

        $events = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            UnleashEvents::METRICS_BUCKET_DESERIALIZATION_FAILED,
            static function (MetricsBucketDeserializationFailedEvent $event) use (&$events): void {
                $events[] = $event;
            }
        );

        $configuration = (new UnleashConfiguration('', '', ''))
            ->setMetricsInterval(60000)
            ->setCache($cache)
            ->setEventDispatcher($dispatcher);
        $instance = new DefaultMetricsHandler(
            new DefaultMetricsSender($this->httpClient, new HttpFactory(), $configuration),
            $configuration
        );

        $instance->handleMetrics(new DefaultFeature('test', true, []), true);

        self::assertCount(1, $events);
        self::assertSame('1700000000;test:1:~:many;~', $events[0]->getSerializedBucket());
        self::assertStringContainsString('count must be a positive integer', $events[0]->getException()->getMessage());

        $stored = $configuration->getMetricsBucketSerializer()->deserialize($cache->get(CacheKey::METRICS_BUCKET));
        $stored->setEndDate(new DateTimeImmutable());
        self::assertSame(['test' => ['yes' => 1, 'no' => 0]], $stored->jsonSerialize()['toggles']);
        self::assertCount(0, $this->requestHistory);
    }
}
