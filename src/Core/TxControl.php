<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Core;

/**
 * Marker of exceptions that only steer a transaction (roll back a dry run, abort a batch, release an
 * idempotency key). Tx rolls back on them like on any exception but never translates them into an
 * error code: they carry an answer, not a failure.
 */
interface TxControl
{
}
