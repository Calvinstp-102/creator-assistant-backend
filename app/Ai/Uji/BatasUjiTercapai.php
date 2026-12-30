<?php

namespace App\Ai\Uji;

use App\Ai\GalatAi;

/** Batas biaya uji model tercapai; panggilannya tidak dilakukan. */
class BatasUjiTercapai extends GalatAi
{
    public function __construct()
    {
        parent::__construct(false, 'batas biaya uji');
    }
}
