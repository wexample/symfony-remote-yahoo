<?php

namespace Wexample\SymfonyRemoteYahoo\DependencyInjection;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Wexample\SymfonyHelpers\DependencyInjection\AbstractWexampleSymfonyExtension;
use Wexample\SymfonyRemote\Helper\ClientOptionsConfigHelper;
use Wexample\SymfonyRemoteYahoo\Service\YahooClient;

class WexampleSymfonyRemoteYahooExtension extends AbstractWexampleSymfonyExtension
{
    public function load(
        array $configs,
        ContainerBuilder $container
    ): void {
        $config = $this->processConfiguration(new Configuration(), $configs);

        $this->loadConfig(
            __DIR__,
            $container
        );

        $container->getDefinition(YahooClient::class)
            ->setArgument('$userAgent', $config['user_agent'])
            ->setArgument('$url', $config['url'])
            ->setArgument('$options', ClientOptionsConfigHelper::createDefinition($config['options']));
    }
}
