# CakePHP Queue Plugin

- [Introduction](#introduction)
- [Quickstart](#quickstart)
    - [Installing the Plugin](#installing-the-plugin)
    - [Dispatchable Job](#dispatchable-job)
- [Dispatchable Jobs](#dispatchable-jobs)
    - [DispatchableInterface and Trait](#dispatchableinterface-and-trait)
    - [DTO / Object Dispatch](#dto-object-dispatch)
    - [Envelope (Metadata)](#envelope-metadata)
    - [ConfigurableInterface](#configurableinterface)
    - [TaggableInterface](#taggableinterface)
    - [SyncSuppressibleInterface](#syncsuppressibleinterface)
- [Command Bus](#command-bus)
    - [Commands](#commands)
    - [Registering Handlers](#registering-handlers)
    - [Dispatching](#dispatching)
    - [Attribute Discovery](#attribute-discovery)
- [Job Middleware](#job-middleware)
    - [Pipeline](#pipeline)
    - [Built-in Middleware](#built-in-middleware)
    - [MiddlewareJob Base Class](#middlewarejob-base-class)
- [Bus Middleware](#bus-middleware)
    - [Wiring](#bus-middleware-wiring)
    - [Built-in Bus Middleware](#built-in-bus-middleware)
    - [Combining Bus Middleware](#combining-bus-middleware)
    - [Choosing a Track](#choosing-a-track)
- [Rate Limiting](#rate-limiting)
    - [RateLimiter](#ratelimiter)
    - [Limits](#limits)
    - [Concurrency Limiter](#concurrency-limiter)
- [Callback Processor](#callback-processor)
    - [Completion Callbacks](#completion-callbacks)
    - [Custom Serializers](#custom-serializers)
- [Sync Mode](#sync-mode)
- [Circuit Breaker](#circuit-breaker)
    - [Quick Start](#circuit-breaker-quick-start)
    - [How It Works](#circuit-breaker-how-it-works)
    - [Configuration](#circuit-breaker-configuration)
    - [What Counts as Success or Failure](#circuit-breaker-outcomes)
    - [Failure Classification](#classifier)
    - [Peak Hours](#peak-hours)
    - [Recovery Strategies](#recovery-strategies)
    - [Events](#circuit-breaker-events)
    - [Console Commands and Status](#control-commands)
    - [Direct Usage](#circuit-breaker-direct-usage)
    - [Advanced Behavior](#circuit-breaker-advanced)
- [Events](#events)
    - [Plugin Events](#plugin-events)
    - [Data Mutators](#data-mutators)
    - [Application Emitters](#application-emitters)

<a name="introduction"></a>
## Introduction

CakePHP Queue (`crustum/cakephp-queue`, namespace `Crustum\Queue`) wraps [cakephp/queue](https://book.cakephp.org/queue/) with helpers for self-dispatching jobs, static queue configuration, tags, optional **sync (in-process) dispatch**, and dispatch lifecycle events.

Jobs can call `::dispatch()` or `::dispatchLater()` through `DispatchableTrait` with an array payload or a DTO/command object. A job can also define its own queue settings with `getQueueConfig()` and attach tags via `createTags()`. Tags and `_uniqueId` travel in message metadata, never inside job data. `JobDataMutators::prepare()` can inject application fields into job data before enqueue. Every dispatch fires `Crustum/Queue.Job.pending` and then `Crustum/Queue.Job.pushed`.

When sync mode handles a job, push is skipped and the job runs in-process. Sync mode uses the same `consumeMiddleware` list and processor config as a worker. Processor events carry `sync => true` in sync mode.

CakePHP Queue provides a message bus for dispatch and consumption. For the consume bus, this plugin introduces middleware for common queue policies. You can skip or delay deliveries, limit sending, run one job at a time, fail permanent errors at once, and slow down after repeated failures. See [Bus Middleware](#bus-middleware).

For more complex cases, this plugin also provides processors. They act as the leaf of the consume bus. They are the last step before your job code runs. Use `MiddlewareProcessor` when jobs declare per-job middleware stacks. Use `CallbackProcessor` when jobs return data and need `then` and `catch` completion callbacks. See [Job Middleware](#job-middleware) and [Callback Processor](#callback-processor).
<a name="quickstart"></a>
## Quickstart

<a name="installing-the-plugin"></a>
### Installing the Plugin

Install via Composer:

```bash
composer require crustum/cakephp-queue
```

> [!NOTE]
> This plugin should be registered in your `config/plugins.php` file.

```bash
bin/cake plugin load Crustum/Queue
```

Alternatively, load the plugin in `config/plugins.php`:

```php
'Crustum/Queue' => [
    'bootstrap' => true,
    'routes' => false,
],
```

Or in `Application.php`:

```php
// In src/Application.php
public function bootstrap(): void
{
    parent::bootstrap();

    $this->addPlugin('Crustum/Queue');
}
```

You must also configure [cakephp/queue](https://book.cakephp.org/queue/) (`Queue` config + workers) as usual.

Publish optional plugin config (requires `crustum/plugin-manifest` in the application):

```bash
bin/cake manifest install --plugin Crustum/Queue
```

That copies `config/crustum_queue.php` into the application. Sync defaults:

```php
// config/crustum_queue.php
'CrustumQueue' => [
    'sync' => filter_var(env('CRUSTUM_QUEUE_SYNC', false), FILTER_VALIDATE_BOOLEAN),
    'syncOnly' => [
        // \App\Job\CriticalPathJob::class,
    ],
],
```

The plugin bootstrap loads `CONFIG/crustum_queue.php` when present, otherwise the plugin’s own `config/crustum_queue.php`.

<a name="dispatchable-job"></a>
### Dispatchable Job

```php
use Cake\Queue\Job\JobInterface;
use Cake\Queue\Job\Message;
use Crustum\Queue\Job\DispatchableInterface;
use Crustum\Queue\Job\DispatchableTrait;
use Interop\Queue\Processor;

class ExampleJob implements JobInterface, DispatchableInterface
{
    use DispatchableTrait;

    public function execute(Message $message): ?string
    {
        return Processor::ACK;
    }
}

ExampleJob::dispatch(['id' => 1]);
ExampleJob::dispatchLater(['id' => 1], 30);
```

<a name="dispatchable-jobs"></a>
## Dispatchable Jobs

<a name="dispatchableinterface-and-trait"></a>
### DispatchableInterface and Trait

Implement `Crustum\Queue\Job\DispatchableInterface` and use `DispatchableTrait` on a `Cake\Queue\Job\JobInterface` class.

`dispatch()`:

1. Serializes DTO/command objects at entry (data stays pure)
2. Merges tags (`TaggableInterface` + job class) into metadata
3. Ensures `_uniqueId` in metadata (generated before produce)
4. Runs data mutators
5. Emits pending → `QueueManager::push` → emits pushed
   **or** (sync): pending → unique claim (unique jobs only) → pushed (`sync => true`) → `SyncJobRunner` (skip push)

`dispatchLater()` with a positive delay always stays async (delay is never executed in-process); `dispatchLater($data, 0)` runs sync when sync mode is on.

<a name="dto-object-dispatch"></a>
### DTO / Object Dispatch

Pass an array or a DTO/command object. Objects are serialized at entry and never mutated:

```php
// Direct job dispatch (plain DTO):
ExampleJob::dispatch(new ExampleDto(id: 7));

// via the bus (command → handler job):
CommandBus::dispatch(new ExampleCommand(id: 7));

// array payload + explicit DTO class also works:
ExampleJob::dispatch(['id' => 7], ['dtoClass' => ExampleDto::class]);
```

The handler restores the typed object from the pure payload:

```php
public function execute(Message $message): ?string
{
    $dto = $message->getDto(ExampleDto::class);

    return Processor::ACK;
}
```

The expected class always comes from job code, never from the message body.

<a name="envelope-metadata"></a>
### Envelope (Metadata)

Tags and `_uniqueId` live in message `metadata`, never inside job data. `_uniqueId` is generated before produce and is the stable instance id used by monitoring to link dispatch ↔ worker regardless of event order.

<a name="configurableinterface"></a>
### ConfigurableInterface

Implement `ConfigurableInterface` and define static configuration on the job:

```php
use Crustum\Queue\Job\ConfigurableInterface;
use Crustum\Queue\Job\DispatchableInterface;
use Crustum\Queue\Job\DispatchableTrait;

class EmbedJob implements JobInterface, DispatchableInterface, ConfigurableInterface
{
    use DispatchableTrait;

    public static ?int $maxAttempts = 3;

    public static function getQueueConfig(): array
    {
        return [
            'config' => 'default',
            'queue' => 'default',
            'maxAttempts' => self::$maxAttempts ?? 3,
            'retryDelay' => 60,
        ];
    }

    // execute(...)
}
```

Named CakePHP Queue configs must exist under `Configure` `Queue.{name}` and be registered with `QueueManager` (via the Cake/Queue plugin bootstrap).

<a name="taggableinterface"></a>
### TaggableInterface

```php
use Crustum\Queue\Job\TaggableInterface;

class TaggedJob implements JobInterface, DispatchableInterface, TaggableInterface
{
    use DispatchableTrait;

    public static function createTags(array|object $data): array
    {
        $package = is_array($data) ? ($data['package'] ?? null) : null;

        return is_string($package) ? ['package:' . $package] : [];
    }

    // execute(...)
}
```

Tags from `createTags()` and the job class name are merged uniquely into message metadata.

<a name="syncsuppressibleinterface"></a>
### SyncSuppressibleInterface

When global sync is on, implement this to keep a job on the broker:

```php
use Crustum\Queue\Job\SyncSuppressibleInterface;

class HeavyReportJob implements JobInterface, DispatchableInterface, SyncSuppressibleInterface
{
    use DispatchableTrait;

    public static function suppressSync(array $data = []): bool
    {
        return true;
    }

    // execute(...)
}
```

<a name="command-bus"></a>
## Command Bus

The plugin provides a `CommandBus` facade for dispatching typed command objects to handler jobs. Commands are lightweight DTOs that carry the intent and payload; the bus maps a command class to its handler job class and delegates to the handler's static dispatch. Whether the job runs sync or async is decided by `CrustumQueue` as usual.

The command DTO is a **leaf**: it implements `CommandMessage` and knows nothing about jobs, the queue, or the bus. Dependencies flow **downward only**, from app code → command → bus → job → queue, and nothing points back up. So:

- **App code never imports job classes.** It depends only on the command DTO and the bus, so swapping a handler job for another (or a different queue backend) does not touch callers.
- **Commands are plain data.** They are safe to construct, serialize, and pass around anywhere; they carry the *intent*, not the execution.
- **The bus owns the mapping.** The command does not need to know which job runs it, and the job's `#[Handles]` attribute keeps the command class itself dependency-free.

<a name="commands"></a>
### Commands

Implement `Crustum\Queue\CommandMessage` on a DTO to make it dispatchable:

```php
use Crustum\Queue\CommandMessage;

class SendWelcomeEmailCommand implements CommandMessage
{
    public function __construct(
        public readonly int $userId,
        public readonly string $locale = 'en',
    ) {
    }
}
```

Commands are plain DTOs hydrated by `DtoManager`. The handler restores them with `$message->getDto(SendWelcomeEmailCommand::class)`.

<a name="registering-handlers"></a>
### Registering Handlers

Register a command→job pair either manually or via attributes:

```php
use Crustum\Queue\CommandBus;

CommandBus::map(SendWelcomeEmailCommand::class, SendWelcomeEmailJob::class);
```

<a name="dispatching"></a>
### Dispatching

```php
CommandBus::dispatch(new SendWelcomeEmailCommand(userId: 42));
CommandBus::dispatchLater(new SendWelcomeEmailCommand(userId: 43, locale: 'fr'), 30);
```

`dispatch()` delegates to the handler job's `::dispatch()`. Sync mode then runs the job in-process, while async mode pushes to the broker, exactly as a direct `SendWelcomeEmailJob::dispatch()` would. The command object is passed through as-is and serialized once at the handler dispatch; it is never cut to an array.

Both accept queue `$overrides` (e.g. `['sync' => true]`) that are forwarded to the handler's static dispatch. Dispatching a command with no registered handler throws a `RuntimeException` (never a bare undefined-key notice).

<a name="attribute-discovery"></a>
### Attribute Discovery

Instead of a manual map, mark the handler job with `#[Handles]` and discover all handlers from your Job folders:

```php
use Crustum\Queue\CommandMessage;
use Crustum\Queue\Handles;

#[Handles(SendWelcomeEmailCommand::class)]
class SendWelcomeEmailJob implements JobInterface, DispatchableInterface
{
    use DispatchableTrait;

    public function execute(Message $message): ?string
    {
        $command = $message->getDto(SendWelcomeEmailCommand::class);
        // $command->userId, $command->locale …
        return Processor::ACK;
    }
}
```

Then build the map in bootstrap:

```php
CommandBus::registerFromAttributes();
```

Discovery scans the app's Job folder (and each loaded plugin's Job folder) via the attribute resolver (`crustum/cakephp-attribute-resolver`); vendor is excluded. Calling `registerFromAttributes()` twice rebuilds the same map, so it is idempotent. Manual `map()` calls remain available as a fallback or for cases outside the scanned scope. The scan is customizable via `$paths`, `$basePath`, and `$excludePaths` (defaults: `['Job/*.php']`, `ROOT/src`, `['vendor', 'tests', 'build', 'tmp']`).

<a name="job-middleware"></a>
## Job Middleware

Per-job execution middleware for queue jobs. A job declares a stack, and each middleware either calls `$next($job, $message)` to run the rest of the chain or returns early to short-circuit it. Skipping returns `ACK` without running the job; deferring re-pushes a delayed copy and `ACK`s the current one; failing returns `REJECT` into the regular failed-job path.

The pipeline is enforced by a processor class, not by the jobs themselves. `Crustum\Queue\Processor\MiddlewareProcessor` is a direct `Interop\Queue\Processor` implementation built on the Cake Queue `JobExecutionTrait` `runJob()` flow with its `processMessage()` choke point. For every message it resolves the job once (container or plain `new`), reads the stack from `MiddlewareAwareInterface::middleware()`, and runs the shared `MiddlewareRunner` core around the job invocation. Consequences of this shape:

- Enforcement is global: any middleware-aware job gets the pipeline with zero per-job boilerplate. Jobs without middleware behave exactly as before (empty stack falls through to the parent call).
- Worker and sync share the processor and bus configuration: both use the same `processor` config and the same `consumeMiddleware` list. See [Sync Mode](#sync-mode).
- The resolved instance is the executed instance: middleware configures the same object that runs, so injected dependencies never diverge between the stack and `execute()`.

Custom processors (batch, callback-style, domain-specific) reuse the identical core at their own inner-execution point via `RunsMiddlewareTrait`, so one pipeline implementation covers every entry point. This is the per-job track. The per-queue consume bus track is documented in [Bus Middleware](#bus-middleware). Both tracks coexist permanently. See [Pipeline](#pipeline) for wiring, [Built-in Middleware](#built-in-middleware) for the ports, [MiddlewareJob Base Class](#middlewarejob-base-class) for the ergonomic subclass.

<a name="pipeline"></a>
### Pipeline

Implement `Crustum\Queue\Contract\MiddlewareAwareInterface` on the job and return middleware from `middleware()`. The `Message` argument allows argument-aware, container-resolved stacks:

```php
use Cake\Queue\Job\Message;
use Crustum\Queue\Contract\MiddlewareAwareInterface;
use Crustum\Queue\Contract\MiddlewareInterface;
use Crustum\Queue\Middleware\Skip;

class SendEmailJob implements JobInterface, DispatchableInterface, MiddlewareAwareInterface
{
    use DispatchableTrait;

    /**
     * @return list<MiddlewareInterface>
     */
    public function middleware(Message $message): array
    {
        return [
            Skip::when($message->getArgument('dry_run') === true),
        ];
    }

    // execute(...)
}
```

Enable the pipeline with one config line (worker and sync paths both resolve the same key):

```php
'Queue' => ['default' => [
    // ...
    'processor' => \Crustum\Queue\Processor\MiddlewareProcessor::class,
]],
```

Custom processors reuse the same shared core at their inner-execution point via `RunsMiddlewareTrait` (resolve once, then `runWithMiddleware()`), so middleware also applies there. Custom middleware implements `MiddlewareInterface::handle(object $job, Message $message, callable $next): mixed`.

<a name="built-in-middleware"></a>
### Built-in Middleware

- `Middleware\Skip::when()` / `::unless()` — guard; skips without calling `$next` and returns `ACK`.
- `Middleware\Release::when()` / `::unless()` — conditional deferral; re-pushes a delayed copy via `QueueManager` (Cake `REQUEUE` is delay-less) and `ACK`s the current one. Releasing in sync mode throws a descriptive exception, since there is no "later" in-process.
- `Middleware\FailOnException` — fail-fast policy; takes a truth-test callback or an exception class list. Matched exceptions jump the message `attempts` to the job `static::$maxAttempts`, so the regular failed-job path records them without burning the retry budget. Unmatched exceptions propagate untouched.
- `Middleware\ThrottlesExceptions` — cross-message failure counting with decay and backoff over `RateLimiter`. Over budget defers; success clears the counter; exceptions support report gates, delete-fast (`REJECT`, no failed row), fail-fast (as in `FailOnException`), otherwise hit the counter and defer with backoff. Fluent configuration: `setWhen()`, `addDeleteWhen()`, `addFailWhen()`, `setReport()`, `setKey()`, `useJobKey()`, `setPrefix()`, `setBackoff()`, `setLimiter()`. Deferral throws in sync mode.
- `Middleware\WithoutOverlapping` — execution-time mutex on Cake Lock. The first holder runs (released in `try`/`finally`); contention re-pushes with delay, or drops the job with `disableRelease()`. Fluent configuration: `setReleaseAfter()`, `disableRelease()`, `setExpireAfter()`, `setPrefix()`, `setShared()`, plus the lock config name in the constructor. Use a non-file lock backend (Redis, Memcached) for distributed workers; the File engine is single-server and has no TTL expiry.
- `Middleware\RateLimited` — named-limiter execution gate (see [Rate Limiting](#rate-limiting)). Over budget defers (or drops with `disableRelease()`); under budget hits every limit and runs. Unregistered limiter names and `Unlimited` pass through. Deferral throws in sync mode.

<a name="middlewarejob-base-class"></a>
### MiddlewareJob Base Class

Extend `Crustum\Queue\Job\MiddlewareJob` for new jobs instead of wiring the runner by hand. `final execute()` makes the pipeline wrapper unskippable within the hierarchy; subclasses implement `doExecute()` plus optionally `middleware()`:

```php
use Crustum\Queue\Job\MiddlewareJob;

class SendEmailJob extends MiddlewareJob
{
    protected function doExecute(Message $message): ?string
    {
        // real work, no pipeline boilerplate
        return Processor::ACK;
    }

    public function middleware(Message $message): array
    {
        return [new Skip($message->getArgument('dry_run') === true)];
    }
}
```

Inside `execute()`, `$this` is the container-resolved executing instance, so injected dependencies are shared between `middleware()` and `doExecute()` with no extra discipline. Opt-in by inheritance: jobs implementing `JobInterface` directly bypass the pipeline.

Do not combine a `MiddlewareJob` subclass with `MiddlewareProcessor` or `CallbackProcessor`. The per-job stack will run twice. Use `MiddlewareJob` on its own, or use a plain job with one of those processors. See [Choosing a Track](#choosing-a-track).

<a name="bus-middleware"></a>
## Bus Middleware

Some policies belong to a queue, not to a job. A queue may need a sending limit. It may need one run at a time. It may need to slow down after repeated provider failures. Bus middleware applies such policies to every delivery on a queue through `consumeMiddleware`.

Your job classes do not change. You do not need to set a processor for bus middleware to run. It works with the default setup and with your own processor config. Worker and sync use the same `consumeMiddleware` list. Bus conditions see delivery data, not the job object. Both tracks coexist: per-job stacks stay available for conditions that need the job instance. See [Choosing a Track](#choosing-a-track).

<a name="bus-middleware-wiring"></a>
### Wiring

Prebuilt instances are the normal form. Add them to the `consumeMiddleware` list of the queue config. This example wires a mail queue:

```php
use Cake\Queue\Bus\Envelope;
use Cake\Queue\Job\Message;
use Crustum\Queue\Bus\Middleware\RateLimitedMiddleware;
use Crustum\Queue\Bus\Middleware\SkipMiddleware;
use Crustum\Queue\Bus\Middleware\ThrottlesExceptionsMiddleware;
use Crustum\Queue\Bus\Middleware\WithoutOverlappingMiddleware;
use Crustum\Queue\Limiter\Limit;

'Queue' => ['default' => [
    // ...
    'consumeMiddleware' => [
        SkipMiddleware::when(
            static fn(Envelope $envelope, Message $message): bool => $message->getDtoClass() === SendEmailDto::class
                && $message->getDto(SendEmailDto::class)->dryRun === true,
        ),
        (new RateLimitedMiddleware('sending', 'limiter_cache'))
            ->setLimiter(
                'sending',
                static fn(Envelope $envelope, Message $message): Limit => Limit::perMinute(100)->setKey('emails'),
            )
            ->setReleaseAfter(30),
        new WithoutOverlappingMiddleware('email', 30, 60, 'lock_config'),
        (new ThrottlesExceptionsMiddleware(10, 600, 'limiter_cache'))
            ->setBackoff(30),
    ],
]],
```

In this example, dry-run mails are skipped before they spend any sending limit. Sending is limited to 100 mails per minute. Jobs with the same lock key do not run at the same time. Provider failures are throttled with a 30 second backoff. The limiter runs before the lock in this list. A job that finds the lock busy has already spent its limiter hit. Move the lock before the limiter when busy-lock jobs must not spend a hit. See [Combining Bus Middleware](#combining-bus-middleware).

Entries can also be factory closures or class names. A factory closure receives the queue container, or `null` when no container is set, and returns the middleware instance. Use a class name only when the middleware is registered in your container or its constructor works without arguments. `WithoutOverlappingMiddleware` and `ThrottlesExceptionsMiddleware` work without arguments. The others need an instance or a factory closure.

```php
'consumeMiddleware' => [
    static fn($container): SkipMiddleware => new SkipMiddleware(true),
    WithoutOverlappingMiddleware::class,
],
```

Use a condition when a policy should apply only to some deliveries. For DTO jobs, check `getDtoClass()` first and then read typed properties through `getDto()`. `getDto()` deserializes the payload into the class you pass, so the check keeps other jobs on a shared queue out. For array jobs, read arguments with `getArgument()`. Conditions can also read target class and method, tags, metadata, and stamps. `ActivationMiddleware` wraps any bus middleware with such a condition. The wrapped policy runs only when the predicate returns strictly `true`. Other deliveries continue without it.

```php
use Crustum\Queue\Bus\Middleware\ActivationMiddleware;
use Crustum\Queue\Bus\Middleware\FailOnExceptionMiddleware;

new ActivationMiddleware(
    new FailOnExceptionMiddleware([RuntimeException::class]),
    static fn(Envelope $envelope, Message $message): bool => $message->getTarget()[0] === SendEmailJob::class,
);
```

<a name="built-in-bus-middleware"></a>
### Built-in Bus Middleware

The bus classes live in `Crustum\Queue\Bus\Middleware` with a `Middleware` suffix. Use the per-job classes from [Built-in Middleware](#built-in-middleware) when a policy needs the job object. Use the bus classes below for queue-wide policy.

- `SkipMiddleware` — use it when a delivery should not run under a condition. Dry runs and disabled batches are the common cases. The job is acknowledged without running and without failing. `when()` and `unless()` take a bool or a closure with signature `(Envelope $envelope, Message $message): bool`. Skip is safe in sync mode.
- `ReleaseMiddleware` — use it when a job must wait without failing. Maintenance windows and upstream readiness checks are the common cases. A delayed copy is queued and the current delivery is acknowledged. The delayed copy keeps the same method, data, DTO class, tags, metadata, and expiry. `when()` and `unless()` take the condition and a delay in seconds. Delay throws in sync mode.
- `ActivationMiddleware` — use it when a wrapped policy should run only for some deliveries on a shared queue. It wraps any bus middleware. The result is strict: only a `true` predicate result runs the wrapped policy. Other deliveries continue without it.
- `FailOnExceptionMiddleware` — use it when an error means this job will never succeed. Invalid cards and permanent validation errors are the common cases. A matching job goes to the failed path at once instead of burning its remaining retries on timeouts, when the job declares max attempts. Unmatched errors keep the normal retry behavior. The constructor takes a `(Throwable $throwable, Envelope $envelope, Message $message): bool` callback or a list of exception class names. In sync mode, the original exception reaches your caller.
- `ThrottlesExceptionsMiddleware` — use it when the same downstream service keeps failing across many jobs. After the configured failures in the decay window, jobs are delayed with backoff instead of hammering the service. A success clears the failure count. Configure gates with `setWhen()`, delete-fast with `addDeleteWhen()`, and fail-fast with `addFailWhen()`. Delete-fast rejects a matching job without a delayed copy. Fail-fast sends a matching job to the failed path at once. `setBackoff()` takes seconds here, unlike the per-job class. An exception can request its own delay by implementing `RetryDelayAwareInterface` with `retryDelay()`. Delay throws in sync mode.
- `RateLimitedMiddleware` — use it when a queue must respect an external quota. Mail sending and provider API limits are the common cases. Register the resolver on the middleware instance with `setLimiter()`. It receives the envelope and the message and returns a `Limit`, an `Unlimited`, or a list of `Limit` values. Under budget, the hit is counted and the job runs. Over budget, the job is delayed with `setReleaseAfter()` or dropped with `disableRelease()`. Delay throws in sync mode. Drop acknowledges without running. Bus resolvers are separate: they do not read the `RateLimiter::setLimiter()` registry used by the per-job class.
- `WithoutOverlappingMiddleware` — use it when the same job must not run at the same time. Duplicate sends and racing report generation are the common cases. The first job runs and holds the lock until it finishes or fails. A contended job is delayed or dropped with `disableRelease()`. Delay throws in sync mode. Drop acknowledges without running.

Use shared cache and lock configs when several workers apply these policies. Redis, Memcached, or APCu work for counters. Redis or Memcached work for locks. File cache and File lock are for local development only.

<a name="combining-bus-middleware"></a>
### Combining Bus Middleware

Entries run in list order. Earlier entries run first. An earlier entry can finish the delivery before later entries run at all. Order therefore decides what counts against a limit, which jobs take a lock, and which failures a failure policy sees.

- Put `SkipMiddleware` and `ReleaseMiddleware` early when skipped or delayed jobs must not spend limit hits or take locks. Put them later when the hit should be spent before the guard decides.
- Put `WithoutOverlappingMiddleware` before `RateLimitedMiddleware` when a job that finds the lock busy must not spend a hit. Put the limiter first when every attempted job should count, even a contended one.
- Put `FailOnExceptionMiddleware` or `ThrottlesExceptionsMiddleware` before other entries when they must see failures from those entries. Choose one failure policy for a failure path unless you tested the combination. Two failure policies can both react to the same error.
- Do not configure the same policy in the bus list and in a per-job stack. It will apply twice. Hits, locks, and failure counts can double.

Sync mode uses the same list. Delay policies throw in sync mode instead of delaying the job. Skip and drop policies simply do not run the job. See [Sync Mode](#sync-mode).

<a name="choosing-a-track"></a>
### Choosing a Track

Both tracks may coexist on one queue. A bus policy that skips or delays a job stops it before the per-job stack runs. A job that passes the bus list still runs its per-job stack. Pick one track per concern. Configuring the same policy in both tracks applies it twice.

Stay on the per-job track when any of these is true:

- A condition, resolver, or callback needs the resolved job instance or its injected state.
- Pipelines are declared per job today.
- A custom processor already runs per-job middleware for your jobs.

Use the bus track when any of these is true:

- Policy is per queue or per service endpoint.
- Conditions are expressible over envelope and message data.
- The same policy must apply to jobs that do not declare a stack.

Queue routing is the third option. Give a job its own queue or queue config when its policy differs permanently. Wire that queue instead of adding conditional entries to a shared queue.

Restrictions apply on the current branch:

- Do not combine `MiddlewareJob` with `MiddlewareProcessor` or `CallbackProcessor`. The per-job stack will run twice. See [MiddlewareJob Base Class](#middlewarejob-base-class).
- Bus conditions and resolvers are envelope and message based. Callbacks that need the job instance stay in the per-job track. This includes old `FailOnException` callbacks with a `(Throwable, job)` signature and old named limiter resolvers with a `(job, Message)` signature.
- BatchQueue composition needs care. A bus skip bypasses batch accounting for that job. A batch job can also report a failure as a completed delivery to failure policies. Test batch queues with throttle and fail-fast policies before combining them.
- Ordering of the new bus middlewares relative to the circuit breaker is not defined here. The breaker `consumeMiddleware` wiring is a precedent for app-owned per-queue wiring only. Do not assume an arbitrary order around the breaker is safe.

<a name="rate-limiting"></a>
## Rate Limiting

Attempt counters with decay windows over Cake Cache (port of `Illuminate\Cache\RateLimiter` plus `Limiters`). Counters need an atomic `increment`. Use Redis, Memcached, or APCu; the File engine is read-modify-write and local-dev only (same rule as the queue `uniqueCache`). Timer TTLs come from the cache config `duration`, so it must cover the longest decay used.

<a name="ratelimiter"></a>
### RateLimiter

```php
use Crustum\Queue\Limiter\RateLimiter;

$limiter = new RateLimiter('limiter_cache_config');

$limiter->hit('emails', 60);                    // record one hit, returns the new count
$limiter->isLimited('emails', 100);             // over budget within the window?
$limiter->getAvailableIn('emails');             // seconds until accessible again
$limiter->getRemaining('emails', 100);          // attempts left
$limiter->getAttempts('emails');                // current count
$limiter->clear('emails');                      // reset count and timer
$limiter->resetAttempts('emails');              // reset count only
$limiter->attempt('emails', 100, $callback, 60); // run unless limited (false when limited)
```

Named limiters are registered with resolvers and read back by name. Resolvers receive the job and the message and return a `Limit`, an `Unlimited`, or a list of `Limit` definitions (duplicate keys get collision-free fallback keys). The bus gate in [Bus Middleware](#built-in-bus-middleware) keeps a separate resolver registry on the middleware instance:

```php
$limiter->setLimiter('sending', static fn(object $job, Message $message): Limit => Limit::perMinute(100)->setKey('emails'));
$limiter->hasLimiter('sending');   // check registration
$limiter->getLimiter('sending');   // resolver closure (null when unregistered)
```

<a name="limits"></a>
### Limits

`Crustum\Queue\Limiter\Limit` definitions are built with factories and tuned fluently:

```php
use Crustum\Queue\Limiter\Limit;

Limit::perSecond(60);
Limit::perMinute(100)->setKey('emails');
Limit::perMinutes(5, 100);
Limit::perHour(500);
Limit::perDay(1000);
Limit::none(); // Unlimited: always runs
```

`setKey()` scopes the counter, `setAfterCallback()` / `setResponseCallback()` attach HTTP-layer hooks, `getFallbackKey()` derives a collision-free key for duplicated definitions. `GlobalLimit` is a keyless limit; `Unlimited` is a pass-through with `PHP_INT_MAX` attempts.

<a name="concurrency-limiter"></a>
### Concurrency Limiter

Slot-based concurrency caps over Cake Lock (up to N holders at once, slots carry a TTL so crashed holders stop blocking):

```php
use Crustum\Queue\Limiter\ConcurrencyLimiterBuilder;

(new ConcurrencyLimiterBuilder('lock_config', 'sending'))
    ->setMaxLocks(5)
    ->setReleaseAfter(60)
    ->setTimeout(3)
    ->setSleep(250)
    ->then(
        static fn() => sendBatch(),
        static fn($e) => logBusy(),
    );
```

`then()` runs the callback inside a slot and releases it afterwards (also on exception); on timeout it calls the failure callback or throws `LimiterTimeoutException`.

<a name="callback-processor"></a>
## Callback Processor

`Crustum\Queue\Processor\CallbackProcessor` is a Cake Queue processor with return-is-data semantics: any return other than an explicit `REJECT` (or an explicit requeue `Result`) is treated as success and the message is `ACK`ed. Only a `Throwable` fails the message (requeue plus the `failed()` hook). Poison messages `REJECT` instead of killing the worker. Wire it like any processor:

```php
'Queue' => ['ai' => [
    // ...
    'processor' => \Crustum\Queue\Processor\CallbackProcessor::class,
]],
```

The middleware pipeline runs at its inner-execution point, so `MiddlewareAwareInterface` jobs get middleware here too.

<a name="completion-callbacks"></a>
### Completion Callbacks

`then` / `catch` payload callbacks travel inside the message and run wherever the job runs; a duck-typed `failed(Throwable, array)` hook fires on failure. Callback failures are logged and swallowed, since callbacks only observe the result and never arbitrate it.

<a name="custom-serializers"></a>
### Custom Serializers

Packing (dispatch side) and unpacking (worker side) share one format definition in `Processor\QueuedCallback` (`pack` / `unpack` / `unpackList`, no global state). The default `SerializableClosureSerializer` needs `laravel/serializable-closure` (composer `suggest`, not required): without it packing throws a descriptive error and unpacking skips. Jobs opt into a custom serializer statically, and no instance is constructed on either side:

```php
use Crustum\Queue\Contract\CallbackSerializerInterface;
use Crustum\Queue\Contract\HasCallbackSerializer;

class MyJob implements JobInterface, HasCallbackSerializer
{
    public static function callbackSerializer(): ?CallbackSerializerInterface
    {
        return new EncryptedSerializer('key');
    }

    // execute(...)
}
```

<a name="sync-mode"></a>
## Sync Mode

Application-wide in-process execution without a worker. Default is **off** (async).

> **Sync mode is dev-first, not a delivery mode.** It exists so you can run jobs in-process during development and tests, with the same bus, processor, and middleware wiring as a worker. It gives **none** of the worker's delivery guarantees: there is no broker, retry, delay, or failed-jobs accounting. The calling code is the worker, so **the caller must handle exceptions**. A job exception (including `Error`) reaches the caller unchanged, reject/requeue surface as a `RuntimeException`, and middleware that would delay a job throws instead of delaying it. Conversely, a duplicate unique dispatch and the guard/drop policies (skip, drop, circuit hold) return normally **without executing** — no exception does not mean the job ran. If the caller retries or falls back to the queue after a failure, jobs must be idempotent, and long-running jobs block the caller (no worker timeout); keep those async via `SyncSuppressibleInterface`.
>
> ```php
> try {
>     MyJob::dispatch($data);
> } catch (Throwable $throwable) {
>     Log::error('Sync dispatch failed, falling back to queue', ['exception' => $throwable]);
>     MyJob::dispatchLater($data, 1); // positive delay stays async
> }
> ```

| Control | Role |
|---------|------|
| `CrustumQueue.sync` / `CRUSTUM_QUEUE_SYNC` | Master switch: `SyncDispatchListener` is attached at bootstrap when true, and lazily on trait dispatch (`::dispatch()` / `::dispatchLater()`) when enabled at runtime afterwards — a direct `QueueManager::push()` after a runtime enable stays async until a trait dispatch attaches the listener; the resolver still decides per dispatch |
| `CrustumQueue.syncOnly` | Optional allow-list of job classes (empty = all eligible) |
| `SyncSuppressibleInterface` | Per-job hard opt-out |

Resolution order: delay → global off → suppress → allow-list miss → sync. The global check runs before the job suppress hook, so a throwing `suppressSync()` cannot break async dispatch when sync is off.

Lifecycle under sync: **pending → unique claim (unique jobs only) → pushed (`sync => true`) → SyncJobRunner**. Sync mode uses the same `consumeMiddleware` list and processor config as a worker. Stamps, metadata, DTO class and expires reach your middleware and your job in the same way. Register stamp types in the queue `stampTypes` config when your middleware needs them in sync mode. Other stamps are dropped. The `stamps` dispatch option is validated like async push. A `stamps` key inside `metadata` is rejected before `pushed` and before execution.

`pushed` means accepted in both modes. A duplicate unique dispatch emits no `pushed`. Async mode reports the duplicate as a skipped push result. Sync mode detects it through the unique claim below. Unique jobs are claimed with `Cache::add()` under a random owner token before execution. A duplicate dispatched while the first copy runs is skipped without executing. The claim is released in a `finally` block after any outcome, but only while the stored token is still ours: a holder whose claim expired and was reclaimed by another dispatch never deletes the successor's claim. The same job can therefore run again right after the previous copy finishes. A unique job on a queue without `uniqueCache` throws a configuration error before `pushed` and before execution.

Delay still stays async. `dispatchLater()` with a positive delay always enqueues normally (`dispatchLater($data, 0)` runs sync when sync is on). Reject, requeue, and thrown exceptions surface to the caller. There is no auto-reenqueue in sync mode. Bus middleware that would delay a job throws in sync mode instead of delaying it. This covers release guards, throttle parks, the rate limit release policy, and overlapping contention with release enabled. Guard and drop policies acknowledge without running. This covers skip, rate limit drop, overlapping drop, and circuit hold. `ActivationMiddleware` follows the inner policy in each case. User `dispatchMiddleware` still does not run in sync mode. Eligibility is decided on the pending event before push. Other pending listeners, such as decorators and emitters, still run whether sync is on or off.

The sync decision is recorded on the pending event by `SyncDispatchListener` and acted on by `DispatchableTrait` after the pending dispatch completes — application code never sees a sync control-flow exception. A pending listener that stops propagation before the decision listener runs opts the dispatch out of sync.

Two sync-only semantics differ from enqueueing. A non-unique job that dispatches itself from `execute()` runs the nested copy immediately (recursion) instead of enqueueing a later delivery, so an unconditional self-dispatch chain exhausts the stack; use a delay, a unique job, or stay async for chained work. And a `Job.pushed` listener that throws prevents sync execution entirely (the unique claim is still released), whereas async the job is already queued when `pushed` fires. Configured `Queue.listener` classes keep the full Cake `implementedEvents()` forms in sync mode (method-name strings, `callable`/`priority` configs, Closures and array callables), with the `sync => true` marker applied before the configured listener runs. The configured listener is attached to a fresh Cake `EventManager` once, before `pushed` and before the job executes, so Cake's own attach validation rejects every malformed entry — including an explicit `null` handler and entries on events that never fire or fire only after the job ran — with an `InvalidArgumentException` naming the listener, and the job never runs (a malformed `Processor.message.exception` handler therefore cannot mask the job's own exception). Handler priorities follow Cake's ordering exactly, including string priorities such as `'high'`, which Cake sorts after numeric priorities.

Two further attach details are intentional. The configured listener's `implementedEvents()` is consulted exactly once, during that fresh-manager attach; the handler list derives its event names and handler buckets from the manager's registered keys, so a stateful map that changes between calls cannot diverge — including for custom processor-dispatched events outside `Processor.message.*`. A throwable raised by the map itself during that single consultation is wrapped as an `InvalidArgumentException` naming the listener, with the original throwable preserved as previous (Cake's worker attach propagates it unwrapped). And validation is unconditional: sync validates the configured listener even when the configured processor exposes no `EventManager` (a plain Interop processor) and the worker path would never attach it, hence never validate it — a malformed listener therefore rejects before `pushed` and execution on such a processor, while with a valid listener the job executes and the configured listener records nothing. This strictness is deliberate dev-first behaviour: misconfiguration surfaces in sync instead of staying silent until a worker with an attachable processor meets it.

<a name="events"></a>
## Events

<a name="plugin-events"></a>
### Plugin Events

Every `::dispatch()` always emits:

| Event | When |
|-------|------|
| `Crustum/Queue.Job.pending` | Before accept (push or sync) |
| `Crustum/Queue.Job.pushed` | After accept: after push, or in sync after the unique claim and before execute (`options.sync` / `$config['sync']`). Duplicate unique dispatches emit no `pushed` in either mode |

Event classes: `JobPendingEvent`, `JobPushedEvent`. Listen via CakePHP `EventManager`:

```php
use Cake\Event\EventManager;

EventManager::instance()->on(
    'Crustum/Queue.Job.pending',
    function ($event): void {
        // $event->getPayload(), getConnection(), getQueue(), …
    },
);
```

Default emission uses `DefaultJobDispatchEmitter` / `EventDispatcher`.

<a name="data-mutators"></a>
### Data Mutators

Register callbacks that run after the envelope and **before** pending events + push/sync:

```php
use Crustum\Queue\Event\JobDataMutators;

JobDataMutators::register(function (string $jobClass, array $data, array $config): array {
    $data['speculum_uuid'] = $uuid;

    return $data;
});
```

`JobDataMutators::clear()` removes all mutators (tests).

Dispatch order: **data mutators** → plugin pending → application pending → (async push **or** sync: pushed then runner). On sync, application pending still runs before the trait catches the internal signal.

<a name="application-emitters"></a>
### Application Emitters

Register an **additive** application emitter for app-specific side effects. Plugin events still fire first:

```php
use Crustum\Queue\Event\JobDispatchEmitterInterface;
use Crustum\Queue\Event\JobDispatchEmitters;

JobDispatchEmitters::set(new AppJobDispatchEmitter());
```

`JobDispatchEmitters::set(null)` or `clear()` removes the application emitter only.

Implement `JobDispatchEmitterInterface`:

- `emitPending(string $jobClass, array $data, array $config): void`
- `emitPushed(string $jobClass, array $data, array $config): void`
- `buildPayload(string $jobClass, array $data, array $config = []): array`

Application emitters run after the plugin pending event even when a pending listener throws: `JobDispatchEmitters` holds the throwable, runs the application pending hook, and only then rethrows it.

<a name="circuit-breaker"></a>
## Circuit Breaker

When a downstream service goes down, queued jobs keep calling it. Each job waits for a timeout, fails, retries, and waits again. Workers spend their time on a dead endpoint while healthy work waits behind it.

The circuit breaker stops that cycle. After enough failures in a window, the circuit opens. Jobs on the protected queue are no longer executed against the service. They are delayed and tried again later. After a timeout, one probe job checks whether the service has recovered.

In this section, a parked job is a job that the breaker did not execute. The breaker pushes a delayed copy of the job back to the queue and acknowledges the current delivery.

<a name="circuit-breaker-quick-start"></a>
### Quick Start

Register the breaker on the queue that calls the service:

```php
use Crustum\Queue\CircuitBreaker\Middleware\CircuitBreakerMiddleware;

'Queue' => ['stripe' => [
    'url' => 'redis://localhost:6379',
    'queue' => 'stripe',
    'consumeMiddleware' => [
        new CircuitBreakerMiddleware('stripe', release: 20),
    ],
]],
```

This protects every job consumed from the `stripe` queue. Your job classes do not change, and you do not need to wire a custom `processor` for the breaker to run. Pass an instance with the service name, as shown above. The service name is a constructor argument, so a bare class name cannot carry it.

<a name="declaring-protection"></a>
#### Protecting Individual Jobs

You may also declare protection on the job class with the repeatable `#[UseCircuitBreakerAttribute]` attribute:

```php
use Cake\Queue\Job\JobInterface;
use Cake\Queue\Job\Message;
use Crustum\Queue\CircuitBreaker\Attribute\UseCircuitBreakerAttribute;
use Interop\Queue\Processor;

#[UseCircuitBreakerAttribute('stripe', release: 20)]
class ChargeCustomerJob implements JobInterface
{
    public function execute(Message $message): ?string
    {
        // Your payment logic.

        return Processor::ACK;
    }
}
```

The attribute accepts the same `release:` and `window:` overrides as the middleware constructor. You may stack several attributes on one job to gate it by several services. Attribute middlewares run outside the queue level middleware, so one shared queue can still gate individual jobs by their own service while the queue level protection applies to every job. When an attribute and the queue level middleware name the same service, the job is gated once: the queue level stage passes straight through, and repeated attributes for one service collapse to the first declaration.

> [!NOTE]
> Keep at least one `CircuitBreakerMiddleware` on the queue when you use attributes. The queue level middleware resolves the attributes declared on the job. An attribute on a queue without any breaker middleware will not run.

<a name="circuit-breaker-how-it-works"></a>
### How It Works

The breaker has three states:

- **Closed**: Jobs run normally. The breaker counts attempts and failures in tumbling windows.
- **Open**: Jobs are not executed. The breaker parks each job with the configured `release` delay and acknowledges the current delivery, so workers stay free for other queues.
- **Half-open**: One probe job is admitted to test recovery. A successful probe closes the circuit. A counted failure reopens it. All other jobs stay parked.

In sync mode there is no later in-process delivery to park a job into. A held job is acknowledged without running, and the downstream service is not called.

#### Example: Stripe Goes Down

Suppose the `stripe` service uses `threshold: 50`, `min_requests: 5`, `timeout: 30`, and `release: 20`, as shown in [Configuration](#circuit-breaker-configuration):

1. Stripe starts returning `503` responses. Jobs still run at full speed. Each job waits out a real timeout before failing, and every failure is tallied in the current window.
2. The window reaches `min_requests` attempts and the failure rate reaches `threshold`. The circuit opens, and `Crustum/Queue.CircuitBreaker.opened` fires with the service name, failure rate, attempts, and failures.
3. From now on, every job on the queue fails fast in the middleware, without a downstream call. The job is parked with a delay of 20 seconds and the current delivery is acknowledged.
4. After 30 seconds, the next job to be checked is admitted as a single probe. The circuit is now half-open, and `Crustum/Queue.CircuitBreaker.half_open` fires. Every other job stays parked.
5. **Stripe recovered**: The probe returns `ACK`, the circuit closes, and `Crustum/Queue.CircuitBreaker.closed` fires. The backlog drains at full speed as the parked delays expire.
6. **Stripe is still down**: The probe fails with a counted failure, the circuit reopens immediately, and the cycle repeats after another timeout. No new failures have to accumulate first.

Without the breaker, every queued job would burn a full downstream timeout retrying against a dead endpoint. With the breaker, the queue stops calling the endpoint within one failure window and resumes automatically when the service answers again.

<a name="circuit-breaker-configuration"></a>
### Configuration

All circuit breaker settings live under `CrustumQueue.CircuitBreaker` in `config/crustum_queue.php`. You configure defaults once and override them per service:

```php
'CrustumQueue' => [
    'CircuitBreaker' => [
        'enabled' => true,
        'default_threshold' => 50,
        'default_timeout' => 60,
        'default_min_requests' => 10,
        'default_release' => 10,
        'default_probe_lock_ttl' => 65,
        'default_window' => 60,
        'services' => [
            'stripe' => [
                'threshold' => 50,
                'timeout' => 30,
                'min_requests' => 5,
                'release' => 20,
                'window' => 60,
            ],
        ],
        'cache' => ['prefix' => 'circuit-breaker'],
    ],
],
```

The available settings are:

| Setting | Default | Description |
| --- | --- | --- |
| `enabled` | `true` (env `CRUSTUM_QUEUE_CIRCUIT_BREAKER_ENABLED`) | Master switch for all breakers. The cache kill-switch key overrides it per store (see [Cache Failures and Kill Switch](#cache-failures-and-kill-switch)). |
| `threshold` / `default_threshold` | `50` | Failure rate percentage that trips the circuit. |
| `timeout` / `default_timeout` | `60` | Seconds before an open circuit admits a probe. |
| `min_requests` / `default_min_requests` | `10` | Minimum attempts in a window before the failure rate is evaluated. |
| `window` / `default_window` | `60` | Seconds per tumbling failure tracking window. |
| `release` / `default_release` | `10` | Seconds to delay a parked job. |
| `probe_lock_ttl` / `default_probe_lock_ttl` | `65` | Seconds to hold the half-open probe slot. |
| `peak_hours_threshold` | None | Failure rate percentage that trips the circuit during peak hours. |
| `peak_hours_start` / `peak_hours_end` | `9` / `17` | Inclusive peak hour range. The window may cross midnight. |
| `failure_classifier` | `DefaultFailureClassifier` | Class that decides whether an error counts as a failure. |
| `recovery_strategy` | `SingleProbeStrategy` | Class that controls half-open probing. |
| `cache.prefix` | `circuit-breaker` | Cache key prefix for breaker state. |

Explicit `window` and `release` arguments on the middleware or breaker take precedence over the service block for those values. A non-default cache or lock config passed to the middleware takes precedence in the same way. Threshold, timeout, `min_requests`, and probe lock TTL always resolve from the service block first and then from the `default_*` values. You may omit the service block entirely: a service name without an entry simply uses the defaults.

Failures are counted in tumbling time buckets. The rate is only evaluated once a bucket has gathered `min_requests` attempts, so a quiet service that never reaches `min_requests` inside one bucket will never trip. Widen `window` for low-volume services until enough attempts accumulate. A failure burst that straddles a bucket boundary is split across two evaluations, so detection can lag by up to one window.

#### Cache Configuration

Breaker state and window counters need different lifetimes. Cake Cache has no per-key TTL, so the plugin registers two cache configs when your application has not defined them: `circuit_breaker` for state with a `duration` of `+24 hours`, and `circuit_breaker_counters` for counters with a `duration` of `+1 hour`. Both defaults use the File engine and are meant for local development.

In production, redefine both config names with a shared Redis, Memcached, or APCu engine before the plugin bootstrap. You may also point one service at differently named stores with the `cache_config`, `counters_cache_config`, and `lock_config` service keys. Counters need an atomic increment shared by all workers, so the File and Array engines are not suitable for production counters. The counters config needs a finite `duration` at least the longest `window` of its services. The state config needs a `duration` at least the longest `timeout`, or `0` on Redis and Memcached, where `0` means no expiry. Run `circuit_breaker check` to validate the resolved configs before deploying. See [Console Commands and Status](#control-commands).

Lock configs follow the same self-registration: when a service sets no `lock_config`, it resolves to the plugin-registered `crustum_circuit_breaker_lock` config (File engine, meant for local development); Cake's `default` lock config is never registered or overridden by the plugin. In production, point `lock_config` at a shared Redis or Memcached lock, or pre-configure that dedicated name with one. `circuit_breaker check` validates the resolved lock config of every service (registered, non-null engine) alongside the cache configs.

> [!TIP]
> Use a lock config shared by all workers in production. The probe slot only excludes other workers when they contend on the same lock store.

<a name="circuit-breaker-outcomes"></a>
### What Counts as Success or Failure

The breaker reads the outcome from the consume pipeline result:

| Outcome | Recorded by the breaker |
| --- | --- |
| `ACK` or a result object with `ACK` status | Success. |
| Thrown exception | Failure through the classifier. The exception is then rethrown unchanged. |
| `REQUEUE` with a recorded job exception | The recorded exception through the classifier. |
| `REQUEUE` without a recorded job exception | Attempt only. No failure is counted. |
| `REJECT` or an already acknowledged result | Nothing is counted. |
| No recognized result | Failure. |

Return `REQUEUE` alone to signal "retry later" without downstream failure evidence. If the job wants the failure counted, it should throw, so the exception reaches the classifier. A missing or unrecognized result counts as a failure because the pipeline produced no outcome at all and the transport would requeue the job blind.

With the default recovery strategy, a probe that ends with `REJECT` frees the probe slot without closing or reopening the circuit. The next job may probe immediately.

A classifier can also exclude an outcome from counting. An excluded failure counts as an attempt only. The job outcome itself does not change: a thrown exception still reaches the worker and its normal retry handling. See [Failure Classification](#classifier).

<a name="classifier"></a>
### Failure Classification

Not all errors indicate that a service is down. By default, only HTTP status `429`, `401`, and `403` never count as failures. Rate limiting and authentication failures are not downstream outages. Everything else counts, so unknown errors trip the breaker instead of slipping through.

| Error | Counts as failure? |
| --- | --- |
| `500`, `502`, `503`, and other server errors | Yes |
| Connection timeout, connection refused, network errors | Yes |
| `429` Too Many Requests | No |
| `401` Unauthorized | No |
| `403` Forbidden | No |
| `400`, `404`, and other client errors | Yes |
| Exception without an HTTP response | Yes |

The Cake Http Client returns a response for every status and never throws on failures. Turn a failed response into a response-carrying exception with the shipped helper:

```php
use Crustum\Queue\CircuitBreaker\Exception\HttpResponseException;

$response = HttpResponseException::throwIfFailed($client->post($url, $data));
```

`throwIfFailed()` returns `2xx` and `3xx` responses untouched. It throws for failed statuses and carries the `Cake\Http\Client\Response` for the classifier. A plain `RuntimeException` thrown after a manual status check counts as a failure, because without the carried response the classifier cannot know the status. Response-carrying exceptions from Guzzle or PSR-7 clients are supported through the same path, and the previous exception chain is walked, so a domain exception that wraps a client exception keeps the carried status.

A typical job therefore looks like this — HTTP failures become exceptions, successful calls return `ACK`:

```php
use Cake\Http\Client;
use Cake\Queue\Job\JobInterface;
use Cake\Queue\Job\Message;
use Crustum\Queue\CircuitBreaker\Exception\HttpResponseException;
use Interop\Queue\Processor;

class SyncInvoiceJob implements JobInterface
{
    public function execute(Message $message): ?string
    {
        $client = new Client();
        HttpResponseException::throwIfFailed(
            $client->post('https://api.example.com/invoices', $message->getArgument())
        );

        return Processor::ACK;
    }
}
```

The job does not handle the thrown exception itself. The consume processor catches throwables from `execute()`, records the throwable as the `jobException` transport property, and returns a handled result (`REQUEUE` while attempts remain) instead of letting it escape the worker. The breaker then reads that recorded exception — or the throwable itself, when a processor lets it propagate — and passes it through the classifier, so a carried `429`/`401`/`403` counts as an attempt only while a carried `500` counts toward opening the circuit. Returning `REQUEUE` without throwing skips this evidence entirely: the breaker counts such outcomes as attempts only, with no failure recorded.

Exceptions thrown by other HTTP clients need no conversion for the breaker: response-carrying exceptions (for example Guzzle's, with the default `http_errors` option) are classified through the same response reading, so the job simply lets them propagate. The one gap is throttling: only `HttpResponseException` implements `RetryDelayAwareInterface`, so with Guzzle the throttle middleware will not honour a `429` response's `Retry-After` header unless the job rethrows it as `HttpResponseException::fromResponse($e->getResponse(), previous: $e)`. With `http_errors` disabled, check the status manually and throw, exactly as with the Cake client above.

#### Rate-Limited Jobs and Retry-After

Classification only keeps `429`s from tripping the circuit; it does not decide when a rate-limited job retries. That side belongs to the throttle middleware: `ThrottlesExceptionsMiddleware` reads the delay from a `RetryDelayAwareInterface` throwable (our `HttpResponseException` parses both the seconds and HTTP-date forms of `Retry-After`, clamped to 30 days) and parks the job with that delay instead of burning its attempts. Order in `consumeMiddleware` matters: list the throttle middleware **before** `CircuitBreakerMiddleware`. The breaker then still sees the thrown `429`, classifies it exempt, and the outer throttle releases the job with the server delay. Listed after the breaker, the swallowed `429` looks like a success to the breaker — and a rate-limited half-open probe would close the circuit without the service actually being called successfully. If sustained throttling should instead be treated as an outage, a custom classifier that counts `429`s achieves that, with the park delay coming from your `release` config rather than the header.

You may override the classification per service with the `failure_classifier` service key:

```php
'services' => [
    'stripe' => [
        'failure_classifier' => \App\CircuitBreaker\StripeFailureClassifier::class,
    ],
],
```

The easiest custom classifier extends the default and overrides specific cases:

```php
<?php
declare(strict_types=1);

namespace App\CircuitBreaker;

use Crustum\Queue\CircuitBreaker\Classifier\DefaultFailureClassifier;
use Throwable;

class StripeFailureClassifier extends DefaultFailureClassifier
{
    /**
     * @param \Throwable $e Caught error
     * @return bool
     */
    public function shouldCount(Throwable $e): bool
    {
        if ($e instanceof RateLimitedException) {
            return false;
        }

        return parent::shouldCount($e);
    }
}
```

The configured class is resolved through the application container when one is set. Without a container it is instantiated by class name. Ignoring a failure type in the classifier only keeps it from tripping the breaker. Handling retry delays for rate-limited jobs stays with the job side, for example with the throttle and release middleware from [Built-in Middleware](#built-in-middleware). Keep the breaker on the queue and the retry decision in the job middleware stack: the breaker asks whether the dependency is down, and the throttle decides how often to retry. Implementing `FailureClassifierInterface` from scratch (without extending the default) is equally supported; the configured class is resolved the same way either way.

<a name="peak-hours"></a>
### Peak Hours

A service may carry a second threshold for business hours, when every transaction matters more than early protection:

```php
'stripe' => [
    'threshold' => 40,
    'peak_hours_threshold' => 60,
    'peak_hours_start' => 9,
    'peak_hours_end' => 17,
],
```

Inside the peak window the breaker trips at `peak_hours_threshold`. Outside the window it trips at `threshold`. Both hours are inclusive, so an end of `17` covers until `17:59` in the application timezone. The window may cross midnight: a start of `22` with an end of `6` covers `22:00` to `06:59`. Without `peak_hours_threshold`, the normal threshold applies at every hour.

<a name="recovery-strategies"></a>
### Recovery Strategies

By default, the `SingleProbeStrategy` admits one probe job while half-open. A successful probe closes the circuit. A counted failure reopens it. You do not need to configure anything for this behavior.

Keep `probe_lock_ttl` above the longest expected probe runtime. The probe slot is held for the whole probe run. Once the TTL elapses without a recorded outcome, another worker may take the slot over, so a probe that dies mid-run frees the circuit after at most one TTL instead of wedging it. A probe job that hangs keeps running after a takeover, so probe jobs should enforce their own time limits.

<a name="oldest-job-probe"></a>
#### Oldest Job Probe

You may elect the oldest held job as the probe instead of admitting whichever job arrives first:

```php
'services' => [
    'stripe' => [
        'recovery_strategy' => \Crustum\Queue\CircuitBreaker\Strategy\OldestJobProbeStrategy::class,
    ],
],
```

While the circuit is open, every held job passes through the middleware once per `release` interval. The strategy keeps the held job with the oldest dispatch time. When the circuit goes half-open, only that job may run. All other jobs stay parked. If the probe fails, the same job stays the probe in the next cycle. It remains the probe until it succeeds or fails for good. When the elected job fails for good and never returns through the middleware, the election is dropped and the next held job takes over.

While open or half-open, the status output shows the current probe candidate in the `probe_candidate` field. The status table shows it in the `Probe` column.

The strategy has two honest limits. Jobs dispatched in the same second tie, and the first job the middleware sees wins. If the elected job is sitting in its `release` delay when the timeout expires, recovery waits for it to come round, up to `release` seconds. That wait is why the strategy is opt-in. Parked copies also land at the tail of the queue like any delayed re-push, so a job dispatched during the outage can still overtake held jobs once the circuit closes. No breaker built on delayed re-push can prevent that.

The election uses the dispatch stamp written by `DispatchableTrait`. Jobs dispatched without the trait do not carry a reliable dispatch time, so the election may not reflect their true age.

#### Custom Recovery Strategies

You may provide your own strategy by implementing `RecoveryStrategyInterface` and referencing it with the `recovery_strategy` service key:

```php
<?php
declare(strict_types=1);

namespace App\CircuitBreaker;

use Crustum\Queue\CircuitBreaker\CircuitBreaker;
use Crustum\Queue\CircuitBreaker\Contract\RecoveryStrategyInterface;

class WarmUpStrategy implements RecoveryStrategyInterface
{
    /**
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @return bool
     */
    public function allowsAttempt(CircuitBreaker $breaker): bool
    {
        // Return true to let this half-open job through.
        // Return false to park the job for a later retry.
    }

    /**
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @return bool
     */
    public function recordSuccess(CircuitBreaker $breaker): bool
    {
        // Return true to fully close the circuit.
        // Return false to keep testing with gradual warm-up.
    }

    /**
     * @param \Crustum\Queue\CircuitBreaker\CircuitBreaker $breaker Breaker
     * @return bool True when this caller still owns the probe
     */
    public function recordFailure(CircuitBreaker $breaker): bool
    {
        // Called when a half-open job fails with a counted failure.
        // Return true when this caller still owns the probe.
        return true;
    }
}
```

Use `$breaker->getKey('your-suffix')` to namespace any cache keys your strategy needs. Strategies that must tell jobs apart implement `JobAwareRecoveryStrategyInterface` instead. The middleware then passes the held job identity to `allowsAttemptFor()` and `observeHeldJob()`, and `getStats()` exposes the elected job as `probe_candidate`.

<a name="circuit-breaker-events"></a>
### Events

The breaker dispatches a Cake event on every state transition. The breaker instance is the event subject, and the service name is always in the payload:

| Event | Payload |
| --- | --- |
| `Crustum/Queue.CircuitBreaker.opened` | `service`, `failure_rate`, `attempts`, `failures` |
| `Crustum/Queue.CircuitBreaker.half_open` | `service` |
| `Crustum/Queue.CircuitBreaker.closed` | `service` |
| `Crustum/Queue.CircuitBreaker.error` | `exception` |

You may listen to transitions through the event manager:

```php
use Cake\Event\EventManager;
use Cake\Log\Log;
use Crustum\Queue\CircuitBreaker\Event\CircuitBreakerOpenedEvent;

EventManager::instance()->on(
    'Crustum/Queue.CircuitBreaker.opened',
    function (CircuitBreakerOpenedEvent $event): void {
        Log::critical("Circuit breaker opened for {$event->service}", [
            'failure_rate' => $event->failureRate,
            'attempts' => $event->attempts,
            'failures' => $event->failures,
        ]);
    },
);
```

The `error` event is dispatched for internal breaker failures in addition to logging. The breaker only emits events. Logging, paging, and metrics belong to your listeners, so you can wire them into whichever monitoring stack you already use. Call `$event->getSubject()->getStats()` inside a listener when you need fresh counters.

<a name="control-commands"></a>
### Console Commands and Status

You may inspect and drive breakers from the console:

```bash
bin/cake circuit_breaker status
bin/cake circuit_breaker status stripe --json
bin/cake circuit_breaker check
bin/cake circuit_breaker check stripe --json
bin/cake circuit_breaker reset stripe
bin/cake circuit_breaker open stripe
bin/cake circuit_breaker close stripe
```

`status` shows the current state, failure rate, request counts, and threshold for each configured service. `reset` closes one service, or all services when no service is given, and clears the counters of the current window. `open` forces a circuit open. The circuit recovers automatically after the configured timeout. `close` forces a circuit closed, which is useful when a service has recovered before its timeout expires.

`check` validates the cache and lock configs that the configured services resolve to. It reports missing configs, a null cache or lock engine, and durations that are too short as errors, and a File or Array counters engine as a warning only. It also validates the numeric service settings (`threshold` 1–100, `min_requests`, `timeout`, and `window` at least 1, `release` at least 0, peak hours within 0–23) instead of letting the breaker silently cast out-of-range values. It exits with an error code on error-level problems, so it can gate deployments. See [Cache Configuration](#circuit-breaker-configuration) for the required durations.

The commands only know services listed in `config/crustum_queue.php`. Naming a service that is not configured is an error exit in every command, not a silent no-op. Dynamic service names cannot be discovered from the console. Inspect those circuits programmatically through `getStats()`. See [Direct Usage](#circuit-breaker-direct-usage).

<a name="status-service"></a>
#### Status Service

The status command reads through `CircuitBreakerStatusService`. You may reuse the same read model in a host controller or dashboard:

```php
<?php
declare(strict_types=1);

namespace App\Controller;

use Cake\Http\Response;
use Crustum\Queue\CircuitBreaker\Service\CircuitBreakerStatusService;

class CircuitBreakerController extends AppController
{
    public function status(): Response
    {
        $status = (new CircuitBreakerStatusService())->readStatus(advance: true, recordHistory: true);

        return $this->response
            ->withType('json')
            ->withStringBody(json_encode($status));
    }
}
```

`readStatus()` returns every configured service mapped by name to its stats and recorded `state_history`, the resolved `enabled` flag (`null` when services on different stores disagree), and a server `timestamp`. The `--json` output of the status command carries the same payload. Reading is side-effect free by default. Pass `advance: true` to move timed-out open circuits to half-open while reading, which matches polling semantics. Pass `recordHistory: true` to write transitions into the history rows while reading. The plugin ships no status page itself.

<a name="circuit-breaker-direct-usage"></a>
### Direct Usage

You may use the breaker directly outside jobs when an application path needs the same guard:

```php
use Crustum\Queue\CircuitBreaker\CircuitBreaker;

$breaker = new CircuitBreaker('stripe');

if (!$breaker->isOpen()) {
    try {
        $result = stripeCharge();
        $breaker->recordSuccess();

        return $result;
    } catch (Throwable $e) {
        $breaker->recordFailure($e);
        throw $e;
    }
}

// The circuit is open. Use a fallback instead.
```

When the circuit is open, your application needs a fallback. Common choices are:

- Return cached or slightly stale data instead of failing the request.
- Call a fallback provider.
- Degrade the feature and queue the work for later.

`isClosed()`, `isOpen()`, `isHalfOpen()`, and `getState()` report the current state. `getStats()` returns the state, attempts, failures, failure rate, `opened_at`, `recovery_at`, timeout, threshold, `min_requests`, window, and the current `probe_candidate` when a job-aware strategy tracks one. `reset()`, `forceOpen()`, and `forceClose()` drive the circuit by hand.

Any service string works, configured or not. An unconfigured name simply uses the `default_*` settings. You may use this for per-recipient circuits inside a job handler, for example one circuit per webhook endpoint:

```php
$breaker = new CircuitBreaker("webhook:{$endpointId}");

if ($breaker->isOpen()) {
    // Park, delay, or fall back for this recipient only.
}
```

Only deliveries to that endpoint are held. Deliveries to every other endpoint keep flowing through the same queue and the same job class.

<a name="circuit-breaker-advanced"></a>
### Advanced Behavior

The sections below cover behavior that only matters for specific setups. You do not need them for a standard per-queue registration.

<a name="unique-jobs-across-parks"></a>
#### Unique Jobs Across Parks

Enable the park-aware client only on connections that serve unique jobs on a breaker-protected queue. A unique job sets `$shouldBeUnique = true` and configures `uniqueCache` on its connection.

Parking a unique job briefly opens a duplicate window. The delayed copy registers the unique entry when it is re-pushed. The unique lock of the parked delivery is then removed when that delivery is acknowledged, milliseconds later. Duplicates pass freely until the parked copy is delivered.

The park-aware client restores the unique entry for parked deliveries. The restore runs after the unique lock removal, so duplicates stay blocked for the whole park wait:

```php
use Crustum\Queue\CircuitBreaker\Client\ParkAwareEnqueueClient;
use Crustum\Queue\CircuitBreaker\Middleware\CircuitBreakerMiddleware;

'Queue' => ['default' => [
    'url' => [
        'transport' => ['dsn' => 'redis://localhost:6379'],
        'extensions' => [
            'breaker_connection' => 'default',
        ],
    ],
    'clientClass' => ParkAwareEnqueueClient::class,
    'uniqueCache' => ['className' => 'Redis', 'prefix' => 'queue_unique_'],
    'consumeMiddleware' => [new CircuitBreakerMiddleware('stripe')],
]],
```

The client receives only the `url` sub-array, never the connection name. The name therefore travels in `url.extensions.breaker_connection`. It must be the connection's own name. An unknown name or a non-string value fails loudly when the client is built. The `url` must use the array form, because a plain DSN string has no place for the key. Without the key, the restore stays disabled.

Non-unique jobs never create a unique entry, so parking behaves as usual without the client. A connection without `uniqueCache` makes the restore a no-op. No worker command changes are involved: any worker that consumes through this client gets the restore behavior.

<a name="park-budget-and-expiry"></a>
#### Park Budget and Expiry

A parked copy is a fresh dispatch. The transport attempt count and expiry of the consumed delivery do not carry over by themselves. The breaker tracks the remaining budget across parks instead, so parks and failures share one budget.

Each park increments the budget. The count starts from the transport attempts the job already burned. A job without a static max attempts gets a budget of one park. A max attempts value of `0` means unlimited parks. The first known expiry is tracked across parks, and each later park forwards only the remaining seconds.

Past the budget or past the deadline, the job is not parked again. It is rejected through the failed path instead. The limit-attempts failed event fires, and the failed job is stored when the queue config enables it.

A per-job `timeout` in the job queue config raises that job's probe lock TTL to `timeout + 5` seconds while it probes. See [Recovery Strategies](#recovery-strategies).

<a name="cache-failures-and-kill-switch"></a>
#### Cache Failures and Kill Switch

Cache trouble is handled by the moment at which it happens:

- If admission cannot be decided because the state backend failed, the middleware logs the error and holds the job with its `release` delay instead of running it blind. In sync mode the error is thrown, because a held copy cannot exist in-process.
- If the enabled flag cannot be read, the error is logged and the configured `enabled` value decides.
- If recording an outcome fails after the job already ran, the error is logged and swallowed in the middleware. Bookkeeping never changes a finished job's fate.

You may also use the cache as a kill switch. Write `false` to `{cache.prefix}:enabled` in the breaker state cache store. The default key is `circuit-breaker:enabled` in the `circuit_breaker` cache config, or in the service `cache_config` store when one is configured. The cache value wins over the `enabled` config, so protection can be disabled without a redeploy. Delete the key to return to the configured value.
