<?php

namespace App\Exceptions;

use RuntimeException;

class InsufficientJobSpotException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Kuota task sudah penuh.');
    }
}
