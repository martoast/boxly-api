<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One change of a customer's phone (users.phone): written by AppServiceProvider whenever it changes, from anywhere. */
class PhoneChange extends Model
{
    protected $fillable = ['user_id', 'old_phone', 'new_phone', 'source', 'changed_by', 'conversation_id'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
