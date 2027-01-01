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
