<?php

namespace Tests\Feature;

use App\Actions\CloudJobAdmission;
use App\Actions\CloudWrappedJobBudget;
use App\Console\CloudDatabaseQueue;
use App\Console\CloudQueueRuntime;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\Queue;
use Tests\TestCase;

class BudgetReviewedNotification extends Notification
{
    public static int $constructs = 0;

    public static int $clones = 0;

    public static int $wakes = 0;

    public static int $serializes = 0;

    public function __construct()
    {
        self::$constructs++;
    }

    public function __clone()
    {
        self::$clones++;
    }

    public function __wakeup()
    {
        self::$wakes++;
    }

    public function __serialize(): array
    {
        self::$serializes++;

        return get_object_vars($this);
    }
}
class BudgetChildNotification extends BudgetReviewedNotification {}
class BudgetReviewedMailable extends Mailable {}
class BudgetChildMailable extends BudgetReviewedMailable {}
class BudgetSubclassWrapper extends SendQueuedNotifications {}

class CloudWrappedJobBudgetTest extends TestCase
{
    private function mappings(): array
    {
        return ['notifications' => [BudgetReviewedNotification::class => 17],
            'mailables' => [BudgetReviewedMailable::class => 19],
            'listeners' => ['Tests\\UnloadedBudgetListener@handle' => 23]];
    }

    private function objects(): array
    {
        return [new SendQueuedNotifications([], new BudgetReviewedNotification),
            new SendQueuedMailable(new BudgetReviewedMailable),
            new CallQueuedListener('Tests\\UnloadedBudgetListener', 'handle', [])];
    }

    public function test_exact_framework_constructors_resolve_only_reviewed_inner_identity(): void
    {
        $inspector = new CloudWrappedJobBudget;
        foreach ($this->objects() as $i => $job) {
            $before = serialize($job);
            $this->assertSame([17, 19, 23][$i], $inspector->seconds($job, $this->mappings(), 30));
            $this->assertSame($before, serialize($job));
            $this->assertNull($job->timeout);
            $this->assertNull($inspector->seconds($job, [], 30));
        }
    }

    public function test_declared_timeouts_are_never_replaced_even_if_invalid(): void
    {
        foreach ($this->objects() as $job) {
            foreach ([0, 5, 80, '17', false] as $timeout) {
                $job->timeout = $timeout;
                $this->assertNull((new CloudWrappedJobBudget)->seconds($job, $this->mappings(), 30));
                $this->assertSame($timeout, $job->timeout);
            }
        }
    }

    public function test_malformed_budgets_and_maximums_fail_closed(): void
    {
        $job = $this->objects()[0];
        foreach ([null, 0, -1, 31, '17', 17.0, true, [], ['seconds' => 17]] as $budget) {
            $map = $this->mappings();
            $map['notifications'][BudgetReviewedNotification::class] = $budget;
            $this->assertNull((new CloudWrappedJobBudget)->seconds($job, $map, 30));
        }
        foreach ([null, 0, -1, 3600, '30', 30.0, true, []] as $maximum) {
            $this->assertNull((new CloudWrappedJobBudget)->seconds($job, $this->mappings(), $maximum));
        }
        foreach ([null, 'invalid', [], ['notifications' => 17]] as $map) {
            $this->assertNull((new CloudWrappedJobBudget)->seconds($job, $map, 30));
        }
        $map = $this->mappings();
        $map['notifications'][BudgetReviewedNotification::class] = 30;
        $this->assertSame(30, (new CloudWrappedJobBudget)->seconds($job, $map, 30));
    }

    public function test_generic_wrappers_subclasses_unknown_inner_and_wrong_method_are_not_allowed(): void
    {
        $jobs = [new BudgetSubclassWrapper([], new BudgetReviewedNotification),
            new SendQueuedNotifications([], new BudgetChildNotification),
            new SendQueuedMailable(new BudgetChildMailable),
            new CallQueuedListener('Tests\\UnloadedBudgetListener', 'anotherMethod', []),
            new CallQueuedListener('Tests\\OtherListener', 'handle', []), (object) ['timeout' => null]];
        foreach ($jobs as $job) {
            $map = $this->mappings();
            $map[get_class($job)] = 12;
            $this->assertNull((new CloudWrappedJobBudget)->seconds($job, $map, 30));
        }
    }

    public function test_malformed_public_fields_and_magic_objects_are_not_executed(): void
    {
        $magic = new class
        {
            public function __get($name)
            {
                throw new \RuntimeException('Magic access is forbidden.');
            }
        };
        $notification = $this->objects()[0];
        $notification->notification = $magic;
        $mail = $this->objects()[1];
        $mail->mailable = $magic;
        $listener = $this->objects()[2];
        foreach ([['class' => $magic], ['class' => '\\Tests\\UnloadedBudgetListener'],
            ['method' => 'handle@bad'], ['method' => $magic], ['data' => $magic]] as $change) {
            $mutated = clone $listener;
            foreach ($change as $key => $value) {
                $mutated->{$key} = $value;
            }
            $this->assertNull((new CloudWrappedJobBudget)->seconds($mutated, $this->mappings(), 30));
        }
        $this->assertNull((new CloudWrappedJobBudget)->seconds($notification, $this->mappings(), 30));
        $this->assertNull((new CloudWrappedJobBudget)->seconds($mail, $this->mappings(), 30));
        $this->assertNull((new CloudWrappedJobBudget)->seconds($magic, $this->mappings(), 30));
    }

    public function test_inspection_does_not_autoload_construct_clone_wake_or_serialize_inner_jobs(): void
    {
        $job = $this->objects()[0];
        $before = [BudgetReviewedNotification::$constructs, BudgetReviewedNotification::$clones, BudgetReviewedNotification::$wakes, BudgetReviewedNotification::$serializes];
        $autoloads = 0;
        $loader = function () use (&$autoloads): void {
            $autoloads++;
        };
        spl_autoload_register($loader);
        try {
            $this->assertSame(17, (new CloudWrappedJobBudget)->seconds($job, $this->mappings(), 30));
            $listener = new CallQueuedListener('Tests\\UnloadedBudgetListener', 'handle', [$job->notification]);
            $this->assertSame(23, (new CloudWrappedJobBudget)->seconds($listener, $this->mappings(), 30));
        } finally {
            spl_autoload_unregister($loader);
        }
        $this->assertSame(0, $autoloads);
        $this->assertSame($before, [BudgetReviewedNotification::$constructs, BudgetReviewedNotification::$clones, BudgetReviewedNotification::$wakes, BudgetReviewedNotification::$serializes]);
    }

    private function payloadQueue(bool $safe): DatabaseQueue
    {
        $database = new SQLiteConnection(fn () => throw new \RuntimeException('No SQL is allowed.'));
        if ($safe) {
            $queue = new class($database, 'jobs', 'trial', 90, false, new CloudJobAdmission, new CloudQueueRuntime) extends CloudDatabaseQueue
            {
                public function inspect(object $job): array
                {
                    return $this->createObjectPayload($job, 'trial');
                }
            };
        } else {
            $queue = new class($database, 'jobs') extends DatabaseQueue
            {
                public function inspect(object $job): array
                {
                    return $this->createObjectPayload($job, 'trial');
                }
            };
        }
        $queue->setContainer($this->app);
        $queue->setConnectionName('producer-inspection');

        return $queue;
    }

    public function test_real_parent_payload_adds_metadata_only_and_preserves_baseline_clone_count(): void
    {
        config(['cloud-wrapped-job-budgets' => $this->mappings(), 'cloud-trial.maximum_job_seconds' => 30]);
        $job = $this->objects()[0];
        $before = serialize($job);
        BudgetReviewedNotification::$clones = 0;
        $baseline = $this->payloadQueue(false)->inspect($job);
        $this->assertSame(1, BudgetReviewedNotification::$clones);
        BudgetReviewedNotification::$clones = 0;
        $actual = $this->payloadQueue(true)->inspect($job);
        $this->assertSame(1, BudgetReviewedNotification::$clones);
        $this->assertSame(17, $actual['timeout']);
        $this->assertNull($baseline['timeout']);
        $this->assertSame($baseline['data']['command'], $actual['data']['command']);
        $this->assertSame($before, serialize($job));
        $this->assertNull($job->timeout);
        $queue = $this->payloadQueue(true);
        $this->assertSame([17, null], $queue->reviewedPayload(json_encode($actual), ['maximum' => 30]));
    }

    public function test_framework_payload_hook_or_explicit_timeout_is_preserved(): void
    {
        config(['cloud-wrapped-job-budgets' => $this->mappings(), 'cloud-trial.maximum_job_seconds' => 30]);
        foreach ([0, 7, 77, 'bad'] as $timeout) {
            $calls = 0;
            Queue::createPayloadUsing(function () use ($timeout, &$calls): array {
                $calls++;

                return ['timeout' => $timeout];
            });
            try {
                $payload = $this->payloadQueue(true)->inspect($this->objects()[0]);
                $this->assertSame($timeout, $payload['timeout']);
                $this->assertSame(1, $calls);
            } finally {
                Queue::createPayloadUsing(null);
            }
        }
        $job = $this->objects()[0];
        $job->timeout = 13;
        $this->assertSame(13, $this->payloadQueue(true)->inspect($job)['timeout']);
    }

    public function test_default_empty_mapping_does_not_allow_generic_wrappers_or_change_source_queue(): void
    {
        config(['cloud-wrapped-job-budgets' => ['notifications' => [], 'mailables' => [], 'listeners' => []],
            'cloud-trial.maximum_job_seconds' => 30]);
        $job = $this->objects()[0];
        $this->assertNull($this->payloadQueue(true)->inspect($job)['timeout']);
        config(['cloud-wrapped-job-budgets' => $this->mappings()]);
        $this->assertNull($this->payloadQueue(false)->inspect($job)['timeout']);
        $payload = $this->payloadQueue(true)->inspect(new BudgetSubclassWrapper([], new BudgetReviewedNotification));
        $this->assertNull($payload['timeout']);
        $this->assertSame([null, 'unreviewed_timeout'], $this->payloadQueue(true)->reviewedPayload(json_encode($payload), ['maximum' => 30]));
    }

    public function test_real_payload_budget_covers_mail_and_listener_without_loading_listener(): void
    {
        config(['cloud-wrapped-job-budgets' => $this->mappings(), 'cloud-trial.maximum_job_seconds' => 30]);
        foreach (array_slice($this->objects(), 1) as $i => $job) {
            $before = serialize($job);
            $baseline = $this->payloadQueue(false)->inspect($job);
            $payload = $this->payloadQueue(true)->inspect($job);
            $this->assertSame([19, 23][$i], $payload['timeout']);
            $this->assertSame($baseline['data']['command'], $payload['data']['command']);
            $this->assertSame($before, serialize($job));
            $this->assertNull($job->timeout);
        }
        $job = $this->objects()[1];
        $job->shouldBeEncrypted = true;
        $payload = $this->payloadQueue(true)->inspect($job);
        $this->assertSame(19, $payload['timeout']);
        $this->assertStringNotContainsString(BudgetReviewedMailable::class, $payload['data']['command']);
        $this->assertNull($job->timeout);
    }
}
