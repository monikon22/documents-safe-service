<?php

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * Timestamp formats used at the edges of the application.
 *
 * Query builder bindings format dates as "Y-m-d H:i:s" and drop the
 * microseconds of the timestamp(6) columns, so builder queries get
 * pre-formatted strings from here.
 */
final class Timestamp
{
    /** MySQL timestamp(6) literal in UTC. */
    public static function db(CarbonInterface $at): string
    {
        return $at->copy()->utc()->format('Y-m-d H:i:s.u');
    }

    /** ISO 8601 in UTC with microseconds, e.g. 2026-12-11T10:00:00.000000Z. */
    public static function iso(CarbonInterface $at): string
    {
        return $at->copy()->utc()->format('Y-m-d\TH:i:s.u\Z');
    }
}
