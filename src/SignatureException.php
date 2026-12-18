<?php

declare(strict_types=1);

namespace Vayno\Integration;

/** A webhook whose signature, age or body cannot be trusted. Answer it with a 400. */
final class SignatureException extends \RuntimeException
{
}
