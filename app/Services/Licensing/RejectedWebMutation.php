<?php

namespace App\Services\Licensing;

use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final class RejectedWebMutation extends RuntimeException
{
    public function __construct(public readonly Response $response)
    {
        parent::__construct('The pharmacy operation must be rolled back.');
    }
}
