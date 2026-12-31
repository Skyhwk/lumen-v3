<?php

namespace App\Models\Greatday\Concerns;

trait UsesGreatdayAuthSupportConnection
{
    public function getConnectionName()
    {
        return config('greatday.produksi_connection', 'mysql');
    }

}
