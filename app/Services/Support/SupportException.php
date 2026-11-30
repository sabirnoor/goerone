<?php

namespace App\Services\Support;

class SupportException extends \RuntimeException
{
    public function __construct(string $message, public int $http = 422)
    {
        parent::__construct($message);
    }
}