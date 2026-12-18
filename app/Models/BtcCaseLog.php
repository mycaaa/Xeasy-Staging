<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BtcCaseLog extends Model
{
    protected $table = 'btc_case_logs';

    public $timestamps = false;

    protected $guarded = ['id'];

    // BTC-HIST-02 (18 Dec 2026): created_at is filled by the database; read it as a date (the history showed no
    // date - 'null' in the app - because the value stayed a plain string)
    protected $casts = ['created_at' => 'datetime'];
}
