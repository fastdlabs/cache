<?php

declare(strict_types=1);

use FastD\Cache\CachePool;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\WaitGroup;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;

final class CachePoolCoroutineTest extends TestCase
{
    private array $config;

    protected function setUp(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is required.');
        }

        $this->config = [
            'redis' => [
                'adapter' => [
                    'class' => FilesystemAdapter::class,
                    'dsn' => 'redis://127.0.0.1:6379/1',
                ],
                'namespace' => 'test',
                'lifetime' => 60,
            ],
            'file' => [
                'adapter' => [
                    'class' => FilesystemAdapter::class,
                    'dsn' => null,
                ],
                'namespace' => 'test_file',
                'lifetime' => 60,
                'directory' => sys_get_temp_dir(),
            ],
        ];
    }

    public function testFpmStyleConnectionsAreShared(): void
    {
        $pool = new TestCachePool($this->config);

        $this->assertSame($pool->connect('redis'), $pool->connect('redis'));
    }

    public function testSameCoroutineKeepsOneConnection(): void
    {
        $pool = new TestCachePool($this->config);
        $same = false;

        Coroutine\run(function () use ($pool, &$same): void {
            $same = $pool->connect('redis') === $pool->connect('redis');
        });

        $this->assertTrue($same);
    }

    public function testConcurrentCoroutinesDoNotShareConnections(): void
    {
        $pool = new TestCachePool($this->config, 2);
        $first = null;
        $second = null;
        $channel = new Channel(1);

        Coroutine\run(function () use ($pool, &$first, &$second, $channel): void {
            $waitGroup = new WaitGroup();

            $waitGroup->add();
            Coroutine::create(function () use ($pool, &$first, $channel, $waitGroup): void {
                $first = $pool->connect('redis');
                $channel->push(true);
                Coroutine::sleep(0.02);
                $waitGroup->done();
            });

            $waitGroup->add();
            Coroutine::create(function () use ($pool, &$second, $channel, $waitGroup): void {
                $channel->pop();
                $second = $pool->connect('redis');
                $waitGroup->done();
            });

            $waitGroup->wait();
        });

        $this->assertNotSame($first, $second);
    }

    public function testIdleConnectionIsReused(): void
    {
        $pool = new TestCachePool($this->config, 1);
        $first = null;
        $second = null;

        Coroutine\run(function () use ($pool, &$first): void {
            $first = $pool->connect('redis');
        });

        Coroutine\run(function () use ($pool, &$second): void {
            $second = $pool->connect('redis');
        });

        $this->assertSame($first, $second);
    }

    public function testPoolExhaustionThrows(): void
    {
        $pool = new TestCachePool($this->config, 1);
        $started = new Channel(1);
        $error = null;

        Coroutine\run(function () use ($pool, $started, &$error): void {
            Coroutine::create(function () use ($pool, $started): void {
                $pool->connect('redis');
                $started->push(true);
                Coroutine::sleep(0.02);
            });

            $started->pop();

            try {
                $pool->connect('redis');
            } catch (RuntimeException $exception) {
                $error = $exception;
            }
        });

        $this->assertInstanceOf(RuntimeException::class, $error);
        $this->assertStringContainsString('exhausted', $error->getMessage());
    }

    public function testPoolSizeMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TestCachePool($this->config, 0);
    }

    public function testCoroutineCacheAdapterIsIsolated(): void
    {
        $pool = new CachePool($this->config);
        $first = null;
        $second = null;

        Coroutine\run(function () use ($pool, &$first): void {
            $first = $pool->getCache('file');
        });

        Coroutine\run(function () use ($pool, &$second): void {
            $second = $pool->getCache('file');
        });

        $this->assertNotSame($first, $second);
    }
}

final class TestCachePool extends CachePool
{
    public array $created = [];

    protected function createConnection(string $key): mixed
    {
        $connection = new stdClass();
        $connection->key = $key;
        $connection->id = count($this->created);
        $this->created[] = $connection;

        return $connection;
    }
}
