<?php

declare(strict_types=1);

namespace App\Weather\Tracking;

final class WeatherTrackingException extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $httpStatus = 503)
    {
        parent::__construct($reason);
    }
}
