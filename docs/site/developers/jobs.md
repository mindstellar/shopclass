---
title: Background jobs
description: "Queue slow work and let cron run it: osc_job_enqueue(), handler registration, retries, batching long work, and the admin queue screen."
sidebar:
  order: 25
---

Some work is too slow to do while somebody waits. Emptying a category with 39,000
listings takes about fifteen minutes; uploading a photo to remote storage takes as long as
the network does. Doing either inside a page load means a request that hangs, and then a
host's `max_execution_time` kills it half-finished.

Put it on the queue instead. Cron runs it.

## The shortest complete example

```php
// In your plugin. Register the handler on the register_jobs hook, so it exists in the
// cron request too -- not only where the job was queued.
osc_add_hook('register_jobs', function () {
    osc_job_register_handler('acme.send_digest', function ($job) {
        acme_send_digest((int) $job->get('user_id'));
    });
    // Optional: how System info > Jobs and the activity log name it.
    osc_job_describe('acme.send_digest', __('Send the weekly digest'), function (array $payload) {
        return sprintf(__('User #%d'), $payload['user_id'] ?? 0);
    });
});

// Anywhere. Queue the work and return immediately.
osc_job_enqueue('acme.send_digest', array('user_id' => $userId));
```

That is the whole API for most plugins.

## Two rules you have to follow

**Put the facts in the payload, not a foreign key.** The job may run long after the row
that created it was deleted, and that is often exactly why it was queued.

```php
// Wrong: the user may be gone by the time this runs.
osc_job_enqueue('acme.send_receipt', array('order_id' => $id));

// Right: carry what the handler needs.
osc_job_enqueue('acme.send_receipt', array(
    'email'  => $user['s_email'],
    'total'  => $order['f_total'],
    'lines'  => $lines,
));
```

**Make the handler safe to run twice.** A job is claimed, not removed. A worker killed
mid-job leaves its row behind and a later tick runs it again. Check before you act, or
choose operations that do not care: deleting a file that is already gone is fine,
charging a card twice is not.

## Naming a job type

A type is `namespace.name`: lower-case letters, digits, underscores and dots, up to 60
characters. The namespace is required. Without it the first plugin to claim `send` would
take the word from every other plugin.

Use your plugin's own prefix: `acme.send_digest`, `acme.mail.retry`. Core uses
`storage.*`, `category.*`, `alerts.*`, `cleanup.*`, `message.*`, `listing.*`, `billing.*`,
`user.*`, `backup.*`, `location.*`, `api.*` and `review.*`.

Core's `review.summary` mails the admin review summary. It is queued with a one-hour `delay` and a `unique_key`, so a busy hour makes one job. It needs the queue to run, like every job.

The filter index uses `search.facet_build` (the full build, a batch of listings per run),
`search.facet_field` (rebuilds one field after its type changes) and `search.facet_pack`
(compacts the table). From the web, the pack job runs only when the table is 128 MB or
smaller; `search:reindex` packs it in the same run.

Core's `listing.unpaid_expire`, `listing.unpaid_remind` and `listing.unpaid_sweep` are
examples of one job per thing: each holds a listing id and does one small job.

An invalid type throws at the call site, not hours later in a cron run.

## One job per thing, not one per change

When the same thing can change many times before cron runs, give the job a
`unique_key`. A waiting job of the same type and key takes the new payload, and its
retries start over, instead of a second job being added:

```php
osc_job_enqueue('acme.reindex', array('item_id' => $id), array('unique_key' => 'item:' . $id));
```

The key is up to 100 characters of printable ASCII with no spaces, compared
exactly. Hash anything else first, such as `sha1($email)`. It is unique per type.
A worker clears it when it picks the job up, so a change that arrives during the run
queues a new job. Each fold also resets the job's start time, so a job queued with a
`delay` waits that long after the last change. `osc_job_enqueue_many()` takes the same
option, or a closure that builds each row's key:

```php
osc_job_enqueue_many('acme.reindex', $payloads, array(
    'unique_key' => fn (array $p) => 'item:' . $p['item_id'],
));
```

## Job priority

The worker takes the oldest job first. Give a type a priority when it should not wait
behind others, or when others should not wait behind it:

```php
osc_job_register_handler('acme.send_receipt', 'acme_send_receipt', array('priority' => 'urgent'));
osc_job_register_handler('acme.import_row', 'acme_import_row', array('priority' => 'low'));
```

- `urgent`: someone is waiting for it, such as an order email or a payment event.
- `normal`: the default.
- `low`: bulk work, such as an import or a rebuild.

The priority belongs to the type, not to one job. For both a fast and a bulk version of the
same work, use two types. While jobs of every priority wait, a batch of 20 takes 13 urgent, 5
normal and 2 low ones, and one of each runs first, so bulk work keeps moving. A job that is already running is never
stopped. Before 7.3 the priority is ignored and the job still runs.

## Work that is too big for one run

A handler that cannot finish in one tick does one batch, says where to carry on from, and
returns. The job is re-queued instead of finishing, and **no attempt is counted against
it**: a batch that worked is not a failure.

```php
osc_job_register_handler('acme.rebuild', function ($job) {
    $offset = (int) $job->get('offset', 0);
    $rows   = acme_next_page($offset, 200);

    foreach ($rows as $row) {
        acme_rebuild($row);
    }

    if (count($rows) === 200) {
        $job->repeat(array('offset' => $offset + 200));
    }
});
```

Nothing is held between batches: no transaction, no lock, no PHP process. That is what
makes the work survivable on a shared host.

## When a job fails

Throw. The queue catches it, records the message, and retries with a growing delay: 1, 2,
4 minutes and so on up to an hour. A job that crashes PHP or hits the memory limit counts as
a failed attempt too. After 8 attempts it stops retrying and the job sits in `error` with its
last message, where **Tools → System info → Jobs** shows it. Nothing is ever dropped silently.

A job whose type nothing registered is treated the same way. The usual cause is a plugin
deactivated with work still queued, and reactivating it is enough to let the jobs run.

When a type fails twice in a row in one run, the rest of that type waits five minutes and
no attempt is counted for it, so a mail server that is down does not hold up other work.

Keep one run of a handler under ten minutes, and use `$job->repeat()` for more. After 15
minutes the queue takes the worker for dead and gives the job to another one.

## What a handler receives

| Call | What it gives you |
|---|---|
| `$job->payload()` | the whole payload, as queued |
| `$job->get($key, $default)` | one payload key |
| `$job->id()` | the queue row id |
| `$job->type()` | the type, e.g. `acme.send_digest` |
| `$job->attempts()` | failures so far; 0 on the first run |
| `$job->storage()` | the storage adapter id, for `storage.*` jobs; otherwise null |
| `$job->repeat($payload, $delay)` | run again instead of finishing |

## The rest of the API

| Function | What it does |
|---|---|
| `osc_job_enqueue($type, $payload, $options)` | queue a job; `$options['delay']` holds it back that many seconds, `$options['unique_key']` folds it into a waiting job |
| `osc_job_enqueue_many($type, $payloads, $options)` | queue many jobs in a few inserts; returns how many |
| `osc_job_ensure($type, $payload, $options)` | queue a job only when none of that type is waiting or running |
| `osc_job_stats($type)` | `pending`, `running` and `error` counts, and `oldest`, when the oldest pending job was created |
| `osc_job_register_handler($type, $handler, $options)` | say which callable runs a type; `$options['priority']` is `urgent`, `normal` or `low` |
| `osc_job_describe($type, $name, $detail)` | name a type for the admin; `$detail` is an optional `fn(array $payload): string` for one job |
| `osc_job_has_handler($type)` | whether anything registered for a type |
| `osc_job_registered_types()` | every registered type, sorted |
| `osc_job_count($status, $type)` | how many jobs are `pending`, `running` or `error` |
| `osc_job_summary()` | all three counts at once |
| `osc_job_run($maxSeconds)` | drain the queue now, rather than waiting for cron |
| `osc_job_retry($id)` | put a job that gave up back on the queue |
| `osc_job_forget($id)` | throw a job that gave up away |
| `osc_job_dead_letters($limit)` | the jobs that gave up, each with its last error |

A payload is stored as JSON in a 64 KB column. `osc_job_enqueue()` throws an
`InvalidArgumentException` for one that is larger, and a `$job->repeat()` payload that
is larger fails the job. Queue an id and read the rest when the job runs.

## Running the queue

Every `cron` run drains it, whichever tier it runs, and an empty queue costs one query.
That is enough for most sites.

Webhook deliveries (`api.webhook_` jobs) are also run right after the response that queued
them, on PHP-FPM and LiteSpeed.

To pick work up sooner than cron runs, add the worker beside it. `jobs:work` drains the
queue and does nothing else, so it is safe to run every minute:

```
* * * * * php /path/to/oc-cli.php jobs:work --max-seconds=50
```

Or keep one worker running with `jobs:work --listen`. With a Redis or Valkey cache, queueing
a job wakes it at once (a delayed job runs within 30 seconds of its time); without one it
looks every five seconds. Every job is still a row in
`t_job_queue`, so cron, `jobs:work` and the listener can run side by side, and turning Redis
off loses nothing. The listener also runs the due scheduled tasks every five minutes, so it
needs no cron line. The Docker image runs it for you.

`php oc-cli.php jobs:status` reports what is waiting and names anything that gave up. Both
exit non-zero when a job has stopped retrying, so a cron log can notice. `php oc-cli.php doctor`
warns about the same, and about work that has waited over an hour.

To alert on it, hook `job_gave_up`. It fires once when a job uses its last try, with the type,
payload, error and job id:

```php
osc_add_hook('job_gave_up', function ($type, $payload, $error, $id) {
    error_log("Job $id ($type) gave up: $error");
});
```

## Seeing what is happening

**Tools → System info → Jobs** lists what is waiting, what is running and what gave up, with
the reason. It can run the queue now, retry a failed job, or throw it away. It also warns
when queued work has no handler.

## Where it is stored

One table, `t_job_queue`. Every job type shares it; there is no per-feature queue table
and you should not add one.
