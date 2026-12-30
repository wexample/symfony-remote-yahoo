<?php

namespace Wexample\SymfonyRemoteYahoo\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Wexample\SymfonyRemote\Helper\ClientOptionsConfigHelper;
use Wexample\SymfonyRemoteYahoo\Service\YahooClient;

class Configuration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('wexample_symfony_remote_yahoo');

        $treeBuilder->getRootNode()
            ->children()
                ->scalarNode('url')->defaultValue(YahooClient::DEFAULT_URL)->info('Where its site reads its charts.')->end()
                ->scalarNode('user_agent')->defaultValue('wexample-symfony-remote-yahoo/1.0')->info('Who asks.')->end()
            ->end()
            ->append(ClientOptionsConfigHelper::createNode(timeout: 30, retries: 5, retryDelay: 2));

        return $treeBuilder;
    }
}
