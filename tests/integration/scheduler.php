<?php

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\CacheSchedulingMutex;
use Illuminate\Console\Scheduling\EventMutex;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Scheduling\SchedulingMutex;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Factory;
use Plugin\SubscribeLb\Plugin;

if (PHP_SAPI !== 'cli') {
    exit;
}

$autoload = $argv[1] ?? dirname(__DIR__, 4) . '/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "Provide the Xboard vendor/autoload.php path.\n");
    exit(2);
}
$loader = require $autoload;
$loader->addPsr4('Plugin\\SubscribeLb\\', dirname(__DIR__, 2) . '/', true);

// Each tick gets a new schedule. The only shared state is this in-memory cache.
$app = new Container();
Container::setInstance($app);
$stores = new class implements Factory {
    private Repository $repo;

    public function __construct()
    {
        $this->repo = new Repository(new ArrayStore());
    }

    public function store($name = null)
    {
        return $this->repo;
    }
};
$app->instance(Factory::class, $stores);
$app->instance(EventMutex::class, new CacheEventMutex($stores));
$app->instance(SchedulingMutex::class, new CacheSchedulingMutex($stores));
$plugin = (new ReflectionClass(Plugin::class))->newInstanceWithoutConstructor();
$launches = [];
foreach (['12:05:41', '12:06:11', '12:06:41', '12:07:11', '12:07:41'] as $stamp) {
    $schedule = new Schedule();
    $plugin->schedule($schedule);
    $tasks = array_values(array_filter($schedule->events(),
        static fn($task) => str_contains((string) $task->command, 'sub-lb:check')));
    if (count($tasks) !== 1) {
        throw new RuntimeException('Missing or duplicate command registration');
    }
    $task = $tasks[0];
    if (!$task->withoutOverlapping || !$task->runInBackground || $task->expiresAt !== 5) {
        throw new RuntimeException('Unexpected overlap settings');
    }
    $clock = new DateTimeImmutable('2026-12-30 ' . $stamp);
    if ($task->onOneServer && !$schedule->serverShouldRun($task, $clock)) {
        continue;
    }
    if (!$task->mutex->create($task) || $task->mutex->create($task)) {
        throw new RuntimeException('Expected an exclusive run lock');
    }
    $launches[] = $stamp;
    $task->mutex->forget($task); // Simulate an exit before the following half-minute tick.
}

if ($launches !== ['12:05:41', '12:06:11', '12:07:11']) {
    throw new RuntimeException('Unexpected scheduling frequency');
}
echo "Scheduler test passed: one run per minute\n";
