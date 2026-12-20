<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Routing\Http;

/**
 * Marker of a throwable that means "the response has been sent" (an Emitter that does not exit, e.g. in
 * tests): the request handler lets it pass instead of turning it into its own 503.
 */
interface ResponseSent extends \Throwable
{
}
