<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Token FCM satu perangkat milik satu akun. */
class DeviceToken extends Model
{
    protected $fillable = ['user_id', 'token', 'platform'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
