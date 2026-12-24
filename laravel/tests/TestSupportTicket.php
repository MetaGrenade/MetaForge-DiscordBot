<?php

namespace MetaForge\Discord\Tests;

use Illuminate\Database\Eloquent\Model;

class TestSupportTicket extends Model
{
    public $timestamps = false;

    protected $table = 'test_support_tickets';

    protected $guarded = [];
}
