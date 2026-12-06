<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An instance of the ksamods-desktop app kept on the player's account, to set up on another
 * computer: its mods and versions, profiles, loader and game settings.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string $data The JSON text as the app sent it: decoding it to a PHP array would turn {} into [].
 * @property string|null $share_slug The address of its public page while the player shares it.
 * @property Carbon|null $updated_at
 * @property-read User|null $user
 */
class SyncedInstance extends Model
{
    protected $guarded = [];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Its mods, as the app keeps them (format 1): `mods` is a mod list, { "format", "mods": [ … ] },
     * each with id, version, and enabled and pinned when they differ from on and not pinned. A
     * bare list is read too. Anything that is not a mod with an id and a version is left out.
     *
     * @return list<array{id: string, version: string, enabled: bool}>
     */
    public function mods(): array
    {
        $data = json_decode($this->data, true);
        $mods = $data['mods'] ?? [];
        $list = is_array($mods) && array_is_list($mods) ? $mods : (is_array($mods['mods'] ?? null) ? $mods['mods'] : []);

        return array_values(array_map(
            fn (array $mod) => ['id' => $mod['id'], 'version' => $mod['version'], 'enabled' => ($mod['enabled'] ?? true) !== false],
            array_filter($list, fn ($mod) => is_array($mod) && is_string($mod['id'] ?? null) && is_string($mod['version'] ?? null)),
        ));
    }

    /**
     * Its mod loader's id, kept as { "id", "version" }, or as a bare id.
     */
    public function loader(): ?string
    {
        $loader = json_decode($this->data, true)['loader'] ?? null;

        return is_string($loader) ? $loader : (is_array($loader) && is_string($loader['id'] ?? null) ? $loader['id'] : null);
    }

    /**
     * Its mod loader's version, when it names one.
     */
    public function loaderVersion(): ?string
    {
        $loader = json_decode($this->data, true)['loader'] ?? null;

        return is_array($loader) && is_string($loader['version'] ?? null) ? $loader['version'] : null;
    }
}
