<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\SyncQueue;
use RuntimeException;

/**
 * A queue connection that behaves like Redis being down (T14d M1): pushes made inside a database transaction wait
 * for the commit (`after_commit`, as the Redis connections), then every push the predicate refuses throws a
 * connection error. Accepted pushes are only recorded ({@see $pushed}); no job runs and no real queue is touched.
 */
final class UnavailableQueue extends SyncQueue
{
    public const string ERROR = 'Connection refused [tcp://redis:6379]';

    /** @var list<object|string> jobs accepted since {@see install()} */
    public static array $pushed = [];

    /**
     * @param  Closure(mixed): bool  $refuses
     */
    public function __construct(bool $afterCommit, private readonly Closure $refuses)
    {
        parent::__construct($afterCommit);
    }

    /**
     * Makes this the default queue connection for the test. `$refuses` decides per job (default: every job).
     *
     * @param  (Closure(mixed): bool)|null  $refuses
     */
    public static function install(?Closure $refuses = null): void
    {
        self::$pushed = [];
        $refuses ??= static fn (mixed $job): bool => true;

        app('queue')->extend('unavailable', static fn (): ConnectorInterface => new class($refuses) implements ConnectorInterface
        {
            /**
             * @param  Closure(mixed): bool  $refuses
             */
            public function __construct(private readonly Closure $refuses) {}

            /**
             * @param  array<string, mixed>  $config
             */
            public function connect(array $config): UnavailableQueue
            {
                return new UnavailableQueue((bool) ($config['after_commit'] ?? false), $this->refuses);
            }
        });

        config()->set('queue.connections.unavailable', ['driver' => 'unavailable', 'after_commit' => true]);
        config()->set('queue.default', 'unavailable');
    }

    /**
     * @param  object|string  $job
     * @param  mixed  $data
     * @param  string|null  $queue
     */
    protected function executeJob($job, $data = '', $queue = null): int
    {
        if (($this->refuses)($job)) {
            throw new RuntimeException(self::ERROR);
        }

        self::$pushed[] = $job;

        return 0;
    }
}
