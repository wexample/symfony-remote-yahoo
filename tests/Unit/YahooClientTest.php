<?php

namespace Wexample\SymfonyRemoteYahoo\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Wexample\PhpApi\Common\ClientOptions;
use Wexample\PhpRemote\Enum\RemoteState;
use Wexample\PhpRemote\Exception\RemoteException;
use Wexample\SymfonyRemote\Tests\Traits\TestCase\RemoteTestCaseTrait;
use Wexample\SymfonyRemoteMarketBroker\Class\MarketCandle;
use Wexample\SymfonyRemoteYahoo\DependencyInjection\WexampleSymfonyRemoteYahooExtension;
use Wexample\SymfonyRemoteYahoo\Service\YahooClient;

class YahooClientTest extends TestCase
{
    use RemoteTestCaseTrait;

    /** @var list<array<string, string>> */
    private array $asked = [];

    /**
     * @param array<string, array{float|int|null, float|int|null, float|int|null, float|int|null, int|null}> $bars open, high, low, close and volume, by moment
     */
    private static function chart(
        array $bars,
        string $interval = '1d',
        string $zone = 'America/New_York',
        ?string $sessionEnd = null
    ): JsonMockResponse {
        $rows = array_values($bars);
        $period = null === $sessionEnd ? [] : ['currentTradingPeriod' => ['regular' => ['end' => new DateTimeImmutable($sessionEnd.' UTC')->getTimestamp()]]];

        return new JsonMockResponse(['chart' => ['result' => [[
            'meta' => ['symbol' => 'GC=F', 'exchangeTimezoneName' => $zone, 'dataGranularity' => $interval] + $period,
            ...([] === $bars ? [] : ['timestamp' => array_map(static fn (string $moment): int => new DateTimeImmutable($moment.' UTC')->getTimestamp(), array_keys($bars))]),
            'indicators' => ['quote' => [array_combine(['open', 'high', 'low', 'close', 'volume'], [array_column($rows, 0), array_column($rows, 1), array_column($rows, 2), array_column($rows, 3), array_column($rows, 4)])]],
        ]], 'error' => null]]);
    }

    private static function refusal(
        int $status,
        string $description
    ): JsonMockResponse {
        return new JsonMockResponse(['chart' => ['result' => null, 'error' => ['code' => 'Bad', 'description' => $description]]], ['http_code' => $status]);
    }

    private function client(MockResponse ...$answers): YahooClient
    {
        return self::build(new MockHttpClient(function (string $method, string $url) use (&$answers): MockResponse {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $this->asked[] = ['path' => parse_url($url, PHP_URL_PATH)] + $query;

            return array_shift($answers) ?? new MockResponse('', ['http_code' => 500]);
        }));
    }

    private static function build(HttpClientInterface $httpClient): YahooClient
    {
        return new YahooClient($httpClient, 'test/1.0', options: new ClientOptions(retries: 1, retryDelay: 0));
    }

    /**
     * @param list<MarketCandle> $candles
     *
     * @return list<string>
     */
    private static function told(array $candles): array
    {
        return array_map(static fn (MarketCandle $candle): string => $candle->openedAt->format('Y-m-d H:i').' '.$candle->close.' '.($candle->volume ?? '-'), $candles);
    }

    public function testItFollowsTheNormOfTheRemotes(): void
    {
        $this->assertRemoteIsNamed(self::build(new MockHttpClient([])));
        $this->assertRemoteChecksOnce(self::build(...));
        $this->assertSame(RemoteState::Up, $this->client(self::chart([]))->checkStatus()->state);
        $this->assertSame('/v8/finance/chart/%5EGSPC', $this->asked[0]['path']);
    }

    public function testADayIsLaidAtMidnightUtcOnTheDayItIsOf(): void
    {
        $candles = $this->client(self::chart([
            '2026-12-24 14:30' => [106.1, 106.3, 105.9, 106.05999755859375, 0],
            // A Sunday, without a price.
            '2026-12-27 05:00' => [null, null, null, null, null],
            '2026-12-28 05:00' => [106, 106.5, 105.95, 106.4000015258789, 1200],
        ]))->readCandles('DX-Y.NYB', 86400, new DateTimeImmutable('2026-12-24 UTC'), new DateTimeImmutable('2026-12-29 UTC'));

        $this->assertSame(['2026-12-24 00:00 106.0599975586 0', '2026-12-28 00:00 106.4000015259 1200'], self::told($candles));
        $this->assertSame(['106', '106.5', '105.95'], [$candles[1]->open, $candles[1]->high, $candles[1]->low]);
        $this->assertSame([
            'path' => '/v8/finance/chart/DX-Y.NYB',
            'interval' => '1d',
            'period1' => (string) new DateTimeImmutable('2026-12-19 UTC')->getTimestamp(),
            'period2' => (string) new DateTimeImmutable('2026-12-30 UTC')->getTimestamp(),
        ], $this->asked[0]);
    }

    public function testADayThatOpensAfterTheEndAskedIsNotMissed(): void
    {
        $candles = $this->client(self::chart([
            '2026-12-29 14:30' => [1, 2, 1, 1.5, 10],
            '2026-12-30 14:30' => [1.5, 3, 1, 2.5, 10],
        ]))->readCandles('^GSPC', 86400, new DateTimeImmutable('2026-12-30 UTC'), new DateTimeImmutable('2026-12-30 08:20 UTC'));

        $this->assertSame(['2026-12-30 00:00 2.5 10'], self::told($candles));
        $this->assertSame((string) new DateTimeImmutable('2026-12-31 08:20 UTC')->getTimestamp(), $this->asked[0]['period2']);
    }

    /**
     * A future's bars are left out of what is asked over a week or less.
     */
    public function testNoSpanIsAskedShorterThanTenDays(): void
    {
        $candles = $this->client(self::chart([
            '2026-12-28 08:00' => [1, 1, 1, 1, 10],
            '2026-12-29 12:00' => [2, 2, 2, 2, 10],
            '2026-12-29 13:00' => [3, 3, 3, 3, 10],
        ], '1h'))->readCandles('GC=F', 3600, new DateTimeImmutable('2026-12-29 12:00 UTC'), new DateTimeImmutable('2026-12-29 12:59 UTC'));

        $this->assertSame(['2026-12-29 12:00 2 10'], self::told($candles));
        $this->assertSame(10 * 86400, (int) $this->asked[0]['period2'] - (int) $this->asked[0]['period1']);
    }

    public function testADayThatOpensBeforeItsMidnightIsNotMissed(): void
    {
        $candles = $this->client(self::chart([
            // Sydney: Tuesday the 22nd's, then Wednesday the 23rd's.
            '2026-12-21 23:00' => [1, 2, 1, 1.5, 10],
            '2026-12-22 23:00' => [1.5, 3, 1, 2.5, 10],
        ], zone: 'Australia/Sydney'))->readCandles('^AXJO', 86400, new DateTimeImmutable('2026-12-23 UTC'));

        $this->assertSame(['2026-12-23 00:00 2.5 10'], self::told($candles));
    }

    public function testTheLastQuoteIsNoBar(): void
    {
        $from = new DateTimeImmutable('-2 days')->setTime(0, 0);
        $day = $from->format('Y-m-d');
        $candles = $this->client(self::chart([
            $day.' 21:00' => [138.18, 138.2, 137.9, 137.92, 0],
            $day.' 22:00' => [137.92, 138, 137.5, 137.6, 0],
            $day.' 22:55:00' => [137.6, 137.6, 137.6, 137.6, 0],
        ], '1h'))->readCandles('NVDA', 3600, $from, extendedHours: true);

        $this->assertSame([$day.' 21:00 137.92 0', $day.' 22:00 137.6 0'], self::told($candles));
        $this->assertSame('true', $this->asked[0]['includePrePost']);
    }

    public function testTheLastDayOfAMarketWithoutDaysIsOne(): void
    {
        $from = new DateTimeImmutable('2026-12-01 UTC');
        $quote = [786.31, 788.96, 780.74, 786.79, 83096];

        $candles = $this->client(self::chart(['2026-12-30 11:05:32' => $quote], zone: 'Asia/Seoul'))->readCandles('^KS200', 86400, $from);
        $this->assertSame(['2026-12-30 00:00 786.79 83096'], self::told($candles));

        // After the days of another, it is the last quote.
        $candles = $this->client(self::chart(['2026-12-29 14:30' => [1, 2, 1, 1.5, 10], '2026-12-30 21:00:01' => $quote]))->readCandles('^GSPC', 86400, $from);
        $this->assertSame(['2026-12-29 00:00 1.5 10'], self::told($candles));
    }

    public function testTheLastQuotePutWhereTheSessionEndsIsNoBar(): void
    {
        $bars = [
            '2026-12-29 05:00' => [1152500, 1160000, 1150000, 1155000, 275240],
            '2026-12-30 05:00' => [1110000, 1121000, 1109000, 1120000, 186763],
            '2026-12-30 06:00' => [1124000, 1124000, 1124000, 1124000, 0],
        ];
        $from = new DateTimeImmutable('2026-12-29 UTC');
        $kept = ['2026-12-29 05:00 1155000 275240', '2026-12-30 05:00 1120000 186763'];

        // Whichever session Yahoo has in mind, the one over or the next.
        foreach (['2026-12-30 06:00', '2027-01-04 06:00'] as $end) {
            $this->assertSame($kept, self::told($this->client(self::chart($bars, '1h', 'Asia/Seoul', $end))->readCandles('000660.KS', 3600, $from)));
        }

        // A session shorter than the days before takes nothing from them; a day's bar is never one.
        $candles = $this->client(self::chart([
            '2026-12-23 20:30' => [1, 2, 1, 2, 10],
            '2026-12-24 17:30' => [2, 3, 2, 3, 10],
            '2026-12-24 18:00' => [3, 3, 3, 3, 0],
        ], '1h', sessionEnd: '2026-12-24 18:00'))->readCandles('NVDA', 3600, new DateTimeImmutable('2026-12-23 UTC'));
        $this->assertSame(['2026-12-23 20:30 2 10', '2026-12-24 17:30 3 10'], self::told($candles));
        $candles = $this->client(self::chart(['2026-12-24 18:00' => [3, 3, 3, 3, 10]], sessionEnd: '2026-12-24 18:00'))->readCandles('NVDA', 86400, new DateTimeImmutable('2026-12-24 UTC'));
        $this->assertSame(['2026-12-24 00:00 3 10'], self::told($candles));
    }

    public function testHoursAreAskedNoFurtherBackThanTheyAreKept(): void
    {
        $this->client(self::chart([], '1h'))->readCandles('GC=F', 3600, new DateTimeImmutable('2010-01-01'));

        $this->assertEqualsWithDelta(time() - 729 * 86400, (int) $this->asked[0]['period1'], 7200);
    }

    public function testASpanWithoutABarIsNoFailure(): void
    {
        $client = $this->client(self::refusal(400, "Data doesn't exist for startDate = 1, endDate = 2"), self::chart([]));

        $this->assertSame([], $client->readCandles('GC=F', 86400, new DateTimeImmutable('2026-12-26')));
        $this->assertSame([], $client->readCandles('GC=F', 86400, new DateTimeImmutable('2026-12-26')));
        $this->assertCount(2, $this->asked);
    }

    public function testARefusalSaysWhy(): void
    {
        $this->expectException(RemoteException::class);
        $this->expectExceptionMessage('NOPE: HTTP 404 No data found, symbol may be delisted');
        $this->client(self::refusal(404, 'No data found, symbol may be delisted'))->readCandles('NOPE', 86400, new DateTimeImmutable('2026-12-26'));
    }

    public function testBarsWiderThanAskedAreRefused(): void
    {
        $this->expectException(RemoteException::class);
        $this->expectExceptionMessage('^GSPC was asked by 1d and came by 1mo.');
        $this->client(self::chart(['2026-12-01 05:00' => [1, 1, 1, 1, 1]], '1mo'))->readCandles('^GSPC', 86400, new DateTimeImmutable('1970-01-01'));
    }

    public function testAnAnswerWithoutAChartIsAChangedFormat(): void
    {
        $this->expectException(RemoteException::class);
        $this->expectExceptionMessage('its format changed');
        // Asked twice: what does not read may read the next time.
        $this->client(new JsonMockResponse(['chart' => []]), new JsonMockResponse(['chart' => []]))->readCandles('GC=F', 86400, new DateTimeImmutable('2026-12-26'));
    }

    public function testAWidthThatIsNotReadIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client()->readCandles('GC=F', 60, new DateTimeImmutable('2026-12-26'));
    }

    public function testTheExtensionBuildsItFromTheBundlesConfiguration(): void
    {
        $client = $this->buildRemoteService(new WexampleSymfonyRemoteYahooExtension(), YahooClient::class, ['user_agent' => 'app/2.0', 'options' => ['retries' => 4]]);

        $this->assertEquals(new ClientOptions(timeout: 30, retries: 4, retryDelay: 2), new ReflectionProperty($client, 'options')->getValue($client));
        $this->assertSame(['User-Agent' => 'app/2.0'], new ReflectionProperty($client, 'headers')->getValue($client));
    }
}
