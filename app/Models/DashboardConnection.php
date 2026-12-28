<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A service the dashboard was connected to with a button (see App\Support\Dashboard\Sources\SearchAccount). The secret is encrypted at rest and never shown. */
class DashboardConnection extends Model
{
    public const SEARCH_CONSOLE = 'search_console';

    public $timestamps = false;

    protected $fillable = ['service', 'secret', 'connected_by', 'connected_at', 'expires_at', 'ended_at'];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return ['secret' => 'encrypted', 'connected_at' => 'datetime', 'expires_at' => 'datetime', 'ended_at' => 'datetime'];
    }
}
