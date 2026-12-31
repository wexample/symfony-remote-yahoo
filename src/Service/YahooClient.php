<?php

namespace Wexample\SymfonyRemoteYahoo\Service;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Wexample\PhpApi\Common\ClientOptions;
use Wexample\PhpRemote\Class\RemoteStatus;
use Wexample\PhpRemote\Exception\RemoteException;
use Wexample\SymfonyRemote\Class\AbstractHttpRemote;
use Wexample\SymfonyRemoteMarketBroker\Class\MarketCandle;
use Wexample\SymfonyRemoteMarketBroker\Helper\DecimalHelper;

/**
 * Yahoo Finance's charts: the bars of a share, a fund, a future, an index or a
 * currency, as its site draws them. Public, no key — and no promise either:
 * what its site reads, it changes when it likes.
 *
 * What it writes that is no bar is left out: a day without a price, the last
 * quote put after the last bar.
 */
class YahooClient extends AbstractHttpRemote
{
    public const string KEY = 'yahoo';

    public const string DEFAULT_URL = 'https://query1.finance.yahoo.com';

    private const int DAY = 86400;

    /** The widths read, as it names them. */
    private const array WIDTHS = [3600 => '1h', self::DAY => '1d'];

    /** How far back it keeps those narrower than a day, a day short of what it says: it refuses a span that goes over. */
    private const string HOURS_BACK = '-729 days';

    /** Asked over a week or less, a future comes back without a bar, and without a word: no span is asked shorter than this. */
    private const int SPAN = 10 * self::DAY;

    /** A session opens on a quarter of an hour, and its bars with it; what comes at another time is the last quote. */
    private const int ON = 900;

    /** How it says a span has no bar, among its refusals. */
    private const string NO_BAR = "Data doesn't exist";

    /** What the status is checked on. */
    private const string CHECKED = '^GSPC';

    public function __construct(
        HttpClientInterface $httpClient,
        string $userAgent,
        private readonly string $url = self::DEFAULT_URL,
        ClientOptions $options = new ClientOptions(timeout: 30, retries: 5, retryDelay: 2),
    ) {
        parent::__construct($httpClient, $options, ['User-Agent' => $userAgent]);
    }

    public function getKey(): string
    {
        return self::KEY;
    }

    public function getLabel(): string
    {
        return 'Yahoo Finance';
    }

    protected function probe(): RemoteStatus
    {
        $this->ask(self::CHECKED, ['interval' => self::WIDTHS[self::DAY], 'range' => '1d']);

        return RemoteStatus::up();
    }

    /**
     * The bars of that symbol (`GC=F`, `NVDA`, `^GSPC`, `EURUSD=X`) that opened
     * in [from, to], oldest first; to the present when `to` is null, the bar
     * still open included. Hours reach two years back, days to the first.
     *
     * A share's prices are those after its splits — in hours, after those the
     * span reaches alone: ended before one, it gives them at the price of the
     * time. The volumes of its hours stay in the shares of the time.
     *
     * A day is laid at midnight UTC on the day it is of where the market
     * trades, whatever the hour it opens there.
     *
     * @param bool $extendedHours a share's hours before and after its session too, which come without a volume
     *
     * @return list<MarketCandle>
     *
     * @throws RemoteException no such symbol, among others
     */
    public function readCandles(
        string $symbol,
        int $seconds,
        DateTimeInterface $from,
        ?DateTimeInterface $to = null,
        bool $extendedHours = false
    ): array {
        $interval = self::WIDTHS[$seconds] ?? throw new InvalidArgumentException(sprintf('Yahoo is not read by bars %d seconds wide.', $seconds));
        $first = $from->getTimestamp();
        $last = ($to ?? new DateTimeImmutable())->getTimestamp();
        [$start, $end] = self::spanOf($seconds, $first, $last);

        $chart = $this->ask($symbol, ['interval' => $interval, 'period1' => $start, 'period2' => $end] + ($extendedHours ? ['includePrePost' => 'true'] : []));

        if (null === $chart) {
            return [];
        }

        // Too long a span may come back in wider bars, without a word.
        if ($interval !== ($chart['meta']['dataGranularity'] ?? null)) {
            throw new RemoteException(self::KEY, sprintf('%s was asked by %s and came by %s.', $symbol, $interval, $chart['meta']['dataGranularity'] ?? 'nothing told'));
        }

        $zone = new DateTimeZone($chart['meta']['exchangeTimezoneName'] ?? 'UTC');
        $quote = $chart['indicators']['quote'][0] ?? [];
        $times = $chart['timestamp'] ?? [];
        $candles = [];

        // A market it keeps no days of has its last one told all the same, alone, at the moment of its last quote.
        $lastDayAlone = self::DAY === $seconds && 1 === count($times);

        // Out of a session, the last quote is put where it ends, on a quarter of an hour too.
        if (self::DAY !== $seconds && [] !== $times && self::endsSession(end($times), $chart['meta'], $zone, $extendedHours)) {
            array_pop($times);
        }

        foreach ($times as $index => $time) {
            $prices = array_map(static fn (string $price): int|float|null => $quote[$price][$index] ?? null, ['open', 'high', 'low', 'close']);

            if (in_array(null, $prices, true) || (0 !== $time % self::ON && ! $lastDayAlone)) {
                continue;
            }

            $opened = self::DAY === $seconds ? self::dayOf($time, $zone) : $time;

            if ($opened >= $first && $opened <= $last) {
                $candles[$opened] = new MarketCandle(
                    new DateTimeImmutable('@'.$opened),
                    $seconds,
                    ...array_map(self::decimal(...), [...$prices, $quote['volume'][$index] ?? null]),
                );
            }
        }

        ksort($candles);

        return array_values($candles);
    }

    /**
     * @param array<string, scalar> $query
     *
     * @return array<string, mixed>|null the chart; null when the span has no bar
     */
    private function ask(
        string $symbol,
        array $query
    ): ?array {
        return $this->request('GET', $this->url.'/v8/finance/chart/'.rawurlencode($symbol), ['query' => $query], static function (ResponseInterface $response) use ($symbol): ?array {
            $status = $response->getStatusCode();

            if (200 === $status) {
                return $response->toArray()['chart']['result'][0] ?? throw new RemoteException(self::KEY, sprintf('%s came without a chart: its format changed.', $symbol));
            }

            $said = json_decode($response->getContent(false), true)['chart']['error']['description'] ?? '';

            return str_starts_with($said, self::NO_BAR) ? null : throw new RemoteException(self::KEY, trim(sprintf('%s: HTTP %d %s', $symbol, $status, $said)));
        });
    }

    /**
     * What to ask for the bars that opened in [first, last]: that and more, cut
     * once read — `SPAN` at least, a day on both sides for those that open away
     * from the midnight they are laid at.
     *
     * @return array{int, int}
     */
    private static function spanOf(
        int $seconds,
        int $first,
        int $last
    ): array {
        $away = self::DAY === $seconds ? self::DAY : 0;
        $oldest = self::DAY === $seconds ? 0 : new DateTimeImmutable(self::HOURS_BACK)->getTimestamp();
        // Widened to the past: what is not there yet does not count.
        $start = max($oldest, min($first - $away, min($last, time()) - self::SPAN));

        return [$start, max($last + $away, $start + self::SPAN)];
    }

    /**
     * Whether the hours read are over at that moment of their day: no bar opens there any more.
     *
     * @param array<string, mixed> $meta
     */
    private static function endsSession(
        int $time,
        array $meta,
        DateTimeZone $zone,
        bool $extendedHours
    ): bool {
        $end = $meta['currentTradingPeriod'][$extendedHours ? 'post' : 'regular']['end'] ?? null;
        $inTheDay = static fn (int $moment): string => new DateTimeImmutable('@'.$moment)->setTimezone($zone)->format('H:i');

        return null !== $end && $inTheDay($time) >= $inTheDay($end);
    }

    /**
     * The day a bar is of where its market trades, at midnight UTC.
     */
    private static function dayOf(
        int $time,
        DateTimeZone $zone
    ): int {
        $local = new DateTimeImmutable('@'.$time)->setTimezone($zone);

        return new DateTimeImmutable($local->format('Y-m-d'), new DateTimeZone('UTC'))->getTimestamp();
    }

    private static function decimal(int|float|null $value): ?string
    {
        return null === $value ? null : DecimalHelper::fromFloat((float) $value);
    }
}
