<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TicketTechnicalControlConversation extends Model
{
    protected $table = 'ticket_technical_control_conversations';
    protected $guarded = [];
    public $timestamps = false;

    public function ticket()
    {
        return $this->belongsTo(TicketTechnicalControl::class, 'ticket_technical_control_id', 'id');
    }
}
