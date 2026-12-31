<?php

namespace Cosmii02\ModpackManager\Models;

use Illuminate\Database\Eloquent\Model;

/** An update policy set in the panel, for servers without a declared one. */
class StoredPackPolicy extends Model
{
    protected $table = 'packmaster_policies';

    protected $fillable = ['server_id', 'settings'];

    protected $casts = ['settings' => 'array'];
}
