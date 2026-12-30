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
        // A day opens east of Greenwich before the midnight it is laid at; asked from the one before.
        $start = self::DAY === $seconds ? $first - self::DAY : max($first, new DateTimeImmutable(self::HOURS_BACK)->getTimestamp());

        $chart = $this->ask($symbol, ['interval' => $interval, 'period1' => max(0, $start), 'period2' => $last] + ($extendedHours ? ['includePrePost' => 'true'] : []));

        if (null === $chart) {
            return [];
        }

        // Too long a span may come back in wider bars, without a word.
        if ($interval !== ($chart['meta']['dataGranularity'] ?? null)) {
            throw new RemoteException(self::KEY, sprintf('%s was asked by %s and came by %s.', $symbol, $interval, $chart['meta']['dataGranularity'] ?? 'nothing told'));
        }

        $zone = new DateTimeZone($chart['meta']['exchangeTimezoneName'] ?? 'UTC');
        $quote = $chart['indicators']['quote'][0] ?? [];
        $candles = [];

        foreach ($chart['timestamp'] ?? [] as $index => $time) {
            $prices = array_map(static fn (string $price): int|float|null => $quote[$price][$index] ?? null, ['open', 'high', 'low', 'close']);

            if (in_array(null, $prices, true) || 0 !== $time % 60) {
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
