<?php

declare(strict_types=1);

namespace App\Weather\Meteosource;

final class InvalidWeatherDataException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Données Meteosource invalides ou indisponibles.');
    }
}
