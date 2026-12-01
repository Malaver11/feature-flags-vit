<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un flag dentro de un cambio propuesto: cómo estaba al proponerlo y cómo quedará.
 *
 * @property int $id
 * @property int $change_request_id
 * @property int $environment_feature_id
 * @property array{enabled: bool, percentage: int, roles: list<string>, users?: list<string>} $old_value
 * @property array{enabled: bool, percentage: int, roles: list<string>, users?: list<string>} $new_value
 */
class ChangeRequestItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['environment_feature_id', 'old_value', 'new_value'];

    protected function casts(): array
    {
        return [
            'old_value' => 'array',
            'new_value' => 'array',
        ];
    }

    /** @return BelongsTo<ChangeRequest, $this> */
    public function changeRequest(): BelongsTo
    {
        return $this->belongsTo(ChangeRequest::class);
    }

    /** @return BelongsTo<EnvironmentFeature, $this> */
    public function state(): BelongsTo
    {
        return $this->belongsTo(EnvironmentFeature::class, 'environment_feature_id');
    }
}
