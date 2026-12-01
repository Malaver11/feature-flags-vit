<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Un ambiente: development, staging o production.
 *
 * @property int $id
 * @property string $key
 * @property string $name
 * @property int $sort_order
 */
class Environment extends Model
{
    protected $fillable = ['key', 'name', 'sort_order'];

    /**
     * Los flags de este ambiente, con su estado (enabled/percentage) en la pivote.
     *
     * @return BelongsToMany<Feature, $this, EnvironmentFeature>
     */
    public function features(): BelongsToMany
    {
        return $this->belongsToMany(Feature::class)
            ->using(EnvironmentFeature::class)
            ->withPivot(['id', 'enabled', 'percentage'])
            ->withTimestamps();
    }
}
