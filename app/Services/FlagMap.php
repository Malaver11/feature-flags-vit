<?php

namespace App\Services;

use App\Models\Application;
use App\Models\Environment;
use App\Models\EnvironmentFeature;
use App\Models\Feature;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Editor del mapa: renombrar, mover a otro módulo y crear grupos en el portal.
 *
 * Es solo orden: lo que reciben los sistemas no puede cambiar. Como el módulo padre
 * manda sobre lo de dentro (FlagEvaluator), mover algo dentro o fuera de un módulo
 * apagado o limitado sí lo cambiaría; en ese caso se rechaza y se dice por qué.
 */
class FlagMap
{
    public function __construct(private FlagEvaluator $evaluator) {}

    /**
     * Cambia el nombre. Vacío = vuelve al que informa el sistema (y el sistema vuelve a
     * poder cambiarlo). Un grupo creado en el portal no tiene nombre del sistema.
     *
     * @throws ValidationException
     */
    public function rename(Feature $feature, ?string $name, User $by): void
    {
        $name = trim((string) $name);

        if ($name === '') {
            if ($feature->created_in_portal) {
                throw ValidationException::withMessages(['name' => 'El grupo necesita un nombre.']);
            }
            $feature->forceFill([
                'name' => $feature->declared()['name'] ?? Str::of($feature->key)->replace(['-', '_'], ' ')->ucfirst()->toString(),
                'name_edited_by' => null,
                'name_edited_at' => null,
            ])->save();

            return;
        }

        if ($name === $feature->name) {
            return;
        }

        $feature->forceFill([
            'name' => $name,
            'name_edited_by' => $by->id,
            'name_edited_at' => now(),
        ])->save();
    }

    /**
     * Lo pone dentro de otro módulo ($parentKey) o arriba del todo (null). Con
     * $fromSystem vuelve a donde lo pone el sistema y el sistema vuelve a decidirlo.
     *
     * @throws ValidationException
     */
    public function move(Feature $feature, ?string $parentKey, bool $fromSystem, User $by): void
    {
        $application = $feature->application;
        $byKey = $this->features($application);

        if ($fromSystem) {
            $declared = $feature->declared()['parent'] ?? null;
            // El padre que declara el sistema puede ya no existir (eliminado).
            $parentKey = $declared !== null && $declared !== $feature->key && $byKey->has($declared) ? $declared : null;
        }

        if ($parentKey !== null) {
            if ($parentKey === $feature->key) {
                throw ValidationException::withMessages(['parent' => 'No se puede poner dentro de sí mismo.']);
            }
            if (! $byKey->has($parentKey)) {
                throw ValidationException::withMessages(['parent' => 'Ese módulo no existe en esta aplicación.']);
            }
            if (in_array($feature->key, $this->ancestorKeys($parentKey, $byKey), true)) {
                throw ValidationException::withMessages([
                    'parent' => "\"{$byKey[$parentKey]->name}\" está dentro de \"{$feature->name}\": no se puede poner dentro de lo suyo.",
                ]);
            }
        }

        if ($parentKey !== $feature->parent_key) {
            $this->assertSameEffect($feature, $parentKey, $byKey);
        }

        $feature->forceFill([
            'parent_key' => $parentKey,
            'parent_edited_by' => $fromSystem ? null : $by->id,
            'parent_edited_at' => $fromSystem ? null : now(),
        ])->save();

        $this->evaluator->forgetApplication($application);
    }

    /**
     * Crea un grupo (un módulo que no está en el código) para juntar cosas: "Ventas".
     * Encendido al 100 % en todos los ambientes, así meter cosas dentro no cambia nada.
     *
     * @throws ValidationException
     */
    public function createGroup(Application $application, string $name, User $by): Feature
    {
        $name = trim($name);
        $slug = Str::slug($name);
        if ($slug === '') {
            throw ValidationException::withMessages(['name' => 'Escribe un nombre con letras o números.']);
        }

        $key = 'modulo-'.Str::limit($slug, 90, '');
        if ($application->features()->withTrashed()->where('key', $key)->exists()) {
            throw ValidationException::withMessages([
                'name' => "Ya hay un módulo o flag con la key {$key} en esta aplicación: usa otro nombre.",
            ]);
        }

        $feature = DB::transaction(function () use ($application, $name, $key, $by) {
            $feature = new Feature(['key' => $key, 'name' => $name]);
            $feature->application_id = $application->id;
            $feature->forceFill([
                'created_in_portal' => true,
                'created_by' => $by->id,
                'name_edited_by' => $by->id,
                'name_edited_at' => now(),
            ])->save();

            foreach (Environment::all() as $environment) {
                EnvironmentFeature::create([
                    'feature_id' => $feature->id,
                    'environment_id' => $environment->id,
                    'enabled' => true,
                    'percentage' => 100,
                ]);
            }

            return $feature;
        });

        $this->evaluator->forgetApplication($application);

        return $feature;
    }

    /**
     * Los flags de la aplicación que cuentan como padres (los que la API envía: también
     * los archivados), con su estado en cada ambiente.
     *
     * @return Collection<string, Feature>
     */
    private function features(Application $application): Collection
    {
        return $application->features()->with('states.environment')->get()->keyBy('key');
    }

    /**
     * Keys de $key y de todos los módulos que lo contienen, hacia arriba.
     *
     * @param  Collection<string, Feature>  $byKey
     * @return list<string>
     */
    private function ancestorKeys(?string $key, Collection $byKey): array
    {
        $keys = [];
        while ($key !== null && $byKey->has($key) && ! in_array($key, $keys, true)) {
            $keys[] = $key;
            $key = $byKey[$key]->parent_key;
        }

        return $keys;
    }

    /**
     * Los módulos que gana o pierde por encima tienen que estar encendidos para todos
     * (100 %, sin limitar por rol) en todos los ambientes. Si no, moverlo cambiaría lo
     * que ven los usuarios: se apagaría o se encendería para alguien.
     *
     * @param  Collection<string, Feature>  $byKey
     *
     * @throws ValidationException
     */
    private function assertSameEffect(Feature $feature, ?string $newParent, Collection $byKey): void
    {
        $before = $this->ancestorKeys($feature->parent_key, $byKey);
        $after = $this->ancestorKeys($newParent, $byKey);
        $changed = array_merge(array_diff($before, $after), array_diff($after, $before));

        foreach ($changed as $key) {
            $module = $byKey[$key];
            foreach ($module->states->sortBy(fn (EnvironmentFeature $state) => $state->environment->sort_order) as $state) {
                $problem = match (true) {
                    ! $state->enabled => 'está apagado',
                    $state->percentage < 100 => "está al {$state->percentage} %",
                    ($state->roles ?? []) !== [] => 'está limitado a algunos roles',
                    default => null,
                };
                if ($problem !== null) {
                    $verb = in_array($key, $after, true) ? 'Meterlo dentro de' : 'Sacarlo de';
                    throw ValidationException::withMessages([
                        'parent' => "\"{$module->name}\" {$problem} en {$state->environment->name}: {$verb} él cambiaría lo que ven los usuarios. "
                            .'Mover solo ordena el mapa; ponlo antes igual que el resto o elige otro sitio.',
                    ]);
                }
            }
        }
    }
}
