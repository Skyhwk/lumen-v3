<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class TicketSamplingConversation extends Model
{
    protected $table = 'ticket_sampling_conversations';
    protected $guarded = [];
    public $timestamps = false;

    public function ticket()
    {
        return $this->belongsTo(TicketSampling::class, 'ticket_sampling_id', 'id');
    }
}
