<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Capacity;

/**
 * What actually happens to visitors at a given load level.
 *
 * Deliberately three states rather than a percentage. "You are at 84% of capacity" is a number
 * nobody acts on; "this is where requests start queueing" is a decision. The boundaries are
 * defined in {@see CapacityModel}, not here, so that a projection row and the summary that
 * describes it can never disagree about what counts as fine.
 */
enum Verdict: string
{
    /** Serving normally, with room to spare. */
    case Ok = 'ok';

    /** Still serving every request, but requests are waiting for resources and latency has grown. */
    case Queueing = 'queueing';

    /** Past the point of usefulness: timeouts, 502s, or waits no visitor will sit through. */
    case Failing = 'failing';

    public function label(): string
    {
        return match ($this) {
            self::Ok => 'Comfortable',
            self::Queueing => 'Queueing',
            self::Failing => 'Falling over',
        };
    }

    /** Maps onto Craft's CP status colours. */
    public function statusColor(): string
    {
        return match ($this) {
            self::Ok => 'green',
            self::Queueing => 'orange',
            self::Failing => 'red',
        };
    }

    public function isAcceptable(): bool
    {
        return $this === self::Ok;
    }
}
