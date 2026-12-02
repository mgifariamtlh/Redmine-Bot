<?php

namespace App\Exceptions;

use RuntimeException;

/** Sinkronisasi lain sedang berjalan (lock masih dipegang). */
class SyncInProgressException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Sinkronisasi sedang berjalan, coba lagi sebentar lagi.');
    }
}
