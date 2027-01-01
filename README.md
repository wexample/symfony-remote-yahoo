# symfony-remote-yahoo

Version: 2.0.0

Yahoo Finance's public charts as a symfony-remote: the bars of a share, a future, an index or a currency, without an account

## Table of Contents

- [Installation](#installation)
- [Introduction](#introduction)

## Installation

```php
// config/bundles.php
Wexample\SymfonyRemote\WexampleSymfonyRemoteBundle::class => ['all' => true],
Wexample\SymfonyRemoteYahoo\WexampleSymfonyRemoteYahooBundle::class => ['all' => true],
```

No key, and nothing to configure:

```yaml
# config/packages/wexample_symfony_remote_yahoo.yaml — every value optional
wexample_symfony_remote_yahoo:
  user_agent: 'my-app/1.0'
  options: { timeout: 30, retries: 5, retry_delay: 2 }    # php-api ClientOptions, in seconds
```

`symfony-remote-yahoo` reads the bars Yahoo Finance draws its charts with: shares, funds, futures, indices, currencies, by day since the first one kept — 1970 for the S&P 500, 1971 for the dollar index — and by hour over two years.

They are public and take no key. They are not an API either: what Yahoo's site reads, Yahoo changes when it likes. `YahooClient` is a `symfony-remote`, so `remote:status` says when that day comes.
