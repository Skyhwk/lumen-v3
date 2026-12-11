<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TicketRLHPConversation extends Model
{
    protected $table = 'ticket_r_lhp_conversations';
    protected $guarded = [];
    public $timestamps = false;

    public function ticket()
    {
        return $this->belongsTo(TicketRLHP::class, 'ticket_r_lhp_id', 'id');
    }
}
