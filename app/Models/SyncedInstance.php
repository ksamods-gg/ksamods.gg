<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An instance of the ksamods-desktop app kept on the player's account, to set up on another
 * computer: its mods and versions, profiles, loader and game settings.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string $data The JSON text as the app sent it: decoding it to a PHP array would turn {} into [].
 * @property Carbon|null $updated_at
 */
class SyncedInstance extends Model
{
    protected $guarded = [];
}
