`symfony-remote-yahoo` reads the bars Yahoo Finance draws its charts with: shares, funds, futures, indices, currencies, by day since the first one kept — 1970 for the S&P 500, 1971 for the dollar index — and by hour over two years.

They are public and take no key. They are not an API either: what Yahoo's site reads, Yahoo changes when it likes. `YahooClient` is a `symfony-remote`, so `remote:status` says when that day comes.
