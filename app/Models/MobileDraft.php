<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MobileDraft extends Model
{
    // Older installations stored drafts in the original, shared device database.
    public function getConnectionName()
    {
        return config('mobile.enabled') ? 'sqlite' : parent::getConnectionName();
    }

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = ['payload' => 'array', 'photos' => 'array', 'receipt' => 'array'];
}
