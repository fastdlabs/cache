<?php

declare(strict_types=1);

namespace FastD\Cache;

use ErrorException;
use Symfony\Component\Cache\Adapter\AbstractAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\MemcachedAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Throwable;

class CachePool
{
    /**
     * @var array<string, AbstractAdapter> process-wide adapters outside coroutines
     */
    protected array $caches = [];

    /**
     * @var array<string, mixed> process-wide connections outside coroutines
     */
    protected array $connections = [];

    /**
     * @var array<string, list<mixed>> idle coroutine connections
     */
    protected array $idleConnections = [];

    /**
     * @var array<string, int> connections created per cache key
     */
    protected array $connectionCount = [];

    public function __construct(protected array $config, protected int $maxConnections = 20)
    {
        if ($this->maxConnections < 1) {
            throw new \InvalidArgumentException('Cache pool size must be at least 1.');
        }
    }

    public function initConnections(): void
    {
        foreach ($this->config as $key => $config) {
            if (isset($config['adapter']['dsn'])) {
                $this->connect($key);
            }
        }
    }

    public function connect(string $key): mixed
    {
        if (!isset($this->config[$key])) {
            throw new ErrorException(sprintf('No set %s cache config.', $key));
        }

        if ($this->inCoroutine()) {
            return $this->coroutineConnection($key);
        }

        if (isset($this->connections[$key])) {
            $connection = $this->connections[$key];

            if (!$this->isConnectionHealthy($connection)) {
                $this->closeConnection($connection);
                unset($this->connections[$key]);
            }
        }

        return $this->connections[$key] ??= $this->createConnection($key);
    }

    /**
     * Acquire one connection for the current coroutine.
     */
    private function coroutineConnection(string $key): mixed
    {
        $coroutine = $this->coroutineClass();
        $context = $coroutine::getContext();
        $slot = 'fastd.cache.connection.' . $key;

        if (isset($context[$slot])) {
            return $context[$slot];
        }

        $connection = $this->acquire($key);
        $context[$slot] = $connection;

        $coroutine::defer(function () use ($context, $slot, $key, $connection): void {
            if (!isset($context[$slot])) {
                return;
            }

            unset($context[$slot]);
            $this->releaseConnection($key, $connection);
        });

        return $connection;
    }

    private function acquire(string $key): mixed
    {
        while (!empty($this->idleConnections[$key])) {
            $connection = array_pop($this->idleConnections[$key]);

            if ($this->isConnectionHealthy($connection)) {
                return $connection;
            }

            $this->closeConnection($connection);
            $this->connectionCount[$key]--;
        }

        $count = $this->connectionCount[$key] ?? 0;

        if ($count >= $this->maxConnections) {
            throw new \RuntimeException(sprintf(
                'Cache pool "%s" exhausted; max connections: %d.',
                $key,
                $this->maxConnections
            ));
        }

        $this->connectionCount[$key] = $count + 1;

        try {
            return $this->createConnection($key);
        } catch (Throwable $throwable) {
            $this->connectionCount[$key]--;
            throw $throwable;
        }
    }

    private function releaseConnection(string $key, mixed $connection): void
    {
        $this->idleConnections[$key][] = $connection;
    }

    public function getAdapter(string $key): AbstractAdapter
    {
        if (!isset($this->config[$key])) {
            throw new ErrorException(sprintf('No set %s cache config.', $key));
        }

        $namespace = $this->config[$key]['namespace'] ?? '';

        if (isset($this->config[$key]['adapter']['dsn'])) {
            $namespace = $this->connect($key);
        }

        return new $this->config[$key]['adapter']['class'](
            $namespace,
            $this->config[$key]['lifetime'] ?? 0,
            $this->config[$key]['directory'] ?? ''
        );
    }

    public function getCache(string $key): AbstractAdapter
    {
        if ($this->inCoroutine()) {
            return $this->coroutineCache($key);
        }

        if (!isset($this->caches[$key])) {
            $this->caches[$key] = $this->getAdapter($key);
        }

        return $this->caches[$key];
    }

    private function coroutineCache(string $key): AbstractAdapter
    {
        $coroutine = $this->coroutineClass();
        $context = $coroutine::getContext();
        $slot = 'fastd.cache.adapter.' . $key;

        if (isset($context[$slot])) {
            return $context[$slot];
        }

        $adapter = $this->getAdapter($key);
        $context[$slot] = $adapter;

        $coroutine::defer(function () use ($context, $slot): void {
            unset($context[$slot]);
        });

        return $adapter;
    }

    private function isConnectionHealthy(mixed $connection): bool
    {
        try {
            if ($connection instanceof \Redis || $connection instanceof \RedisCluster) {
                return (bool) $connection->ping();
            }

            if ($connection instanceof \Memcached) {
                $stats = $connection->getStats();

                return $stats !== [];
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function closeConnection(mixed $connection): void
    {
        try {
            if ($connection instanceof \Redis || $connection instanceof \RedisCluster) {
                $connection->close();
            } elseif ($connection instanceof \Memcached) {
                $connection->quit();
            }
        } catch (Throwable) {
            // A dead connection is already unusable; dropping it is enough.
        }
    }

    protected function createConnection(string $key): mixed
    {
        $config = $this->config[$key]['adapter'];
        $dsn = $config['dsn'];

        return match (parse_url($dsn, PHP_URL_SCHEME)) {
            'redis', 'rediss' => RedisAdapter::createConnection($dsn, $config['options'] ?? []),
            'memcached' => MemcachedAdapter::createConnection($dsn, $config['options'] ?? []),
            default => throw new \InvalidArgumentException('Unsupported DSN scheme: ' . parse_url($dsn, PHP_URL_SCHEME))
        };
    }

    private function inCoroutine(): bool
    {
        $coroutine = $this->coroutineClass();

        return $coroutine !== null && $coroutine::getCid() > 0;
    }

    /**
     * @return class-string|null
     */
    private function coroutineClass(): ?string
    {
        return class_exists('Swoole\\Coroutine') ? 'Swoole\\Coroutine' : null;
    }
}
