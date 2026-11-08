<?php

namespace App\Weather;

use Symfony\Component\HttpClient\MockHttpClient;

final class OfflineHttpClient extends MockHttpClient
{
    public function __construct()
    {
        parent::__construct(static function (): never {
            throw new \LogicException('Les appels HTTP externes sont désactivés en mode local simulé.');
        });
    }
}
