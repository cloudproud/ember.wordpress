<?php
/** Inspect the installed plugin through WP-CLI without exposing credentials. */

$phase = $args[0];
$hook = 'ember_wordpress_drain';
$events = [];
foreach (_get_cron_array() as $timestamp => $hooks) {
    foreach ($hooks[$hook] ?? [] as $event) {
        $events[] = $event + ['timestamp' => $timestamp];
    }
}
$scheduled = in_array($phase, ['due', 'drained', 'wp', 'saturated'], true);
if (count($events) !== (int) $scheduled || ($scheduled && ($events[0]['interval'] !== 300 || $events[0]['args'] !== []))) {
    WP_CLI::error("Unexpected drain schedule: $phase");
}

$connection = get_site_option('ember_wordpress_connection');
if ($phase === 'absent') {
    if ($connection !== false || glob('/var/www/.ember-*')) {
        WP_CLI::error('Managed connection or private files left behind');
    }
    return;
}
if (!is_array($connection) || count($connection) !== 4 || !preg_match('/^[a-f0-9]{32}$/D', $connection['id'])
    || $connection['service'] !== 'shop' || !is_int($connection['created']) || $connection['created'] <= 0
    || $connection['scheduler'] !== ($phase === 'external' ? 'external' : 'wp')) {
    WP_CLI::error("Unexpected connection metadata: $phase");
}
$dir = '/var/www/.ember-' . $connection['id'];
foreach ([$dir => 0700, "$dir/queue" => 0700, "$dir/connection.key" => 0600] as $path => $mode) {
    if (realpath($path) !== $path || (fileperms($path) & 0777) !== $mode) {
        WP_CLI::error('Missing or insecure managed storage');
    }
}
if ($phase === 'saturated') {
    // Fill the real encrypted queue and simulate a delayed scheduler without sleeping ten minutes.
    $client = new Ember\Client(new Ember\Config(phpQueue: "$dir/queue"));
    $client->start();
    for ($i = 0; $i < 320; ++$i) {
        $client->tracer()->startSpan('backlog')->end();
        $client->flush();
    }
    $client->finish();
    foreach (glob("$dir/queue/[0-9]*") as $file) {
        touch($file, time() - 660);
    }
}
if (in_array($phase, ['due', 'drained', 'external'], true)) {
    $pending = 0;
    foreach (glob("$dir/queue/*") as $file) {
        $contents = file_get_contents($file);
        if (str_contains($contents, 'emberkey1_') || str_contains($contents, 'private-example')) {
            WP_CLI::error('Plaintext data in queue');
        }
        if (ctype_digit(basename($file)) && $contents !== '') {
            ++$pending;
        }
    }
    if ($phase === 'due') {
        if (!$pending || filesize("$dir/queue/worker") !== 0) {
            WP_CLI::error('Expected local capture without synchronous delivery');
        }
        // Make the actual recurring event runnable now without enabling traffic-driven cron.
        $event = $events[0];
        if (!wp_unschedule_event($event['timestamp'], $hook) || !wp_schedule_event(time() - 1, $event['schedule'], $hook)) {
            WP_CLI::error('Could not advance drain event');
        }
    } elseif ($pending) {
        WP_CLI::error("Queue not empty after $phase: check drain, cron and admin-post capture");
    } elseif ($phase === 'drained' && (!filesize("$dir/queue/worker") || $events[0]['timestamp'] <= time())) {
        WP_CLI::error('Drain did not run or reschedule');
    }
}
