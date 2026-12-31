## A market's bars

```php
$days = $yahoo->readCandles('GC=F', 86400, from: new DateTimeImmutable('2000-01-01'));
$hours = $yahoo->readCandles('NVDA', 3600, from: new DateTimeImmutable('-30 days'), extendedHours: true);
```

Each is a `MarketCandle`, the bar every broker of `symfony-remote-market-broker` gives: when it opened, its four prices, its volume. Oldest first; without `to`, up to now, the bar still open included.

- **A day** is laid at midnight UTC on the day it is of where the market trades: Tuesday's in Sydney on Tuesday, though it opened on Monday evening in London. A day's price is known at its end, so from the next midnight on.
- **An hour** opens when its market says: a share's session at half past nine in New York. `extendedHours` adds those before and after it, which come without a volume.
- **Its quotes come late**, by ten to twenty minutes on many exchanges and at times much more: an hour just closed is not whole yet.
- **Seoul's hours** stop at 15:00, half an hour before it closes: how it ends is told by its day.
- **A market without days**, as Seoul's index `^KS200`, has its last one alone, whatever the span asked: read it every day to keep them.
- **A short span** is asked wider than it is, and cut once read: over a week or less, Yahoo gives a future's bars no more, without a word.
- A width other than these two is refused, and so is a span that comes back in wider bars than asked: Yahoo does that without a word when a span is long.

A share's prices are those after its splits, its dividends not taken off. In hours, the span asked has to reach the split: one that ends before it gives them at the price of the time. The volumes of its hours stay in the shares of the time, those of its days are told in today's.

What Yahoo writes that is no bar — a day without a price, the last quote put after the last bar — is left out.

## A few symbols

| | | | |
|---|---|---|---|
| Gold, future | `GC=F` | S&P 500 | `^GSPC` |
| Oil, WTI, future | `CL=F` | Euro in dollars | `EURUSD=X` |
| S&P 500, future | `ES=F` | Dollar in yen | `JPY=X` |
| Nvidia | `NVDA` | Dollar index | `DX-Y.NYB` |
