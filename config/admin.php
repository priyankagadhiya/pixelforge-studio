<?php

/*
 * The admin report (App\Admin). Plain values, no env: nothing here differs between environments.
 */
return [

    /*
    | The report covers at most this many UTC days, the most GET /usage accepts.
    */
    'max_range_days' => 92,

    /*
    | A queued or processing generation older than this (from submitted_at, or created_at
    | when it was never submitted) is listed as stuck. The poller touches updated_at on every
    | run, so that column says nothing about how long a generation has been waiting.
    */
    'stuck_after_minutes' => 30,

    /*
    | Rows shown per problem list. The counts above each list are always exact.
    */
    'problem_list_limit' => 50,

    /*
    | Rows shown in the per-user section, highest revenue first. The user count is always exact.
    */
    'user_list_limit' => 100,

    /*
    | The GET /usage answer is cached per date range; a failed call is not cached as an
    | answer but makes the page leave Pixelforge alone for at least this long (or for the
    | Retry-After, if that is longer).
    */
    'usage_cache_seconds' => 600,
    'usage_backoff_seconds' => 60,

];
