<?php

namespace App\Console\Commands;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Reparación transaccional del módulo Proveedores.
 *
 * Solo corrige datos derivados: permisos `suppliers.*` faltantes, asignación
 * explícita de `suppliers.view` / `suppliers.show` a un rol y filas pivote
 * huérfanas. No borra proveedores, no toca archivos y no modifica el esquema.
 *
 * Sin `--apply` solo simula (dry-run). Toda escritura ocurre dentro de
 * DB::transaction(): cualquier excepción hace rollback completo.
 */
class SuppliersRepair extends Command
{
    protected $signature = 'suppliers:repair
                            {--apply : Ejecutar los cambios (sin esta opción solo simula)}
                            {--grant-role= : Nombre exacto del rol al que asignar suppliers.view y suppliers.show}
                            {--prune-orphans : Eliminar filas pivote huérfanas de equipment_supplier y part_supplier}';

    protected $description = 'Reparación transaccional del módulo Proveedores (permisos faltantes y pivotes huérfanos).';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $pruneOrphans = (bool) $this->option('prune-orphans');
        $roleOption = $this->option('grant-role');
        $role = null;

        if (filled($roleOption)) {
            $role = Role::query()->where('name', $roleOption)->first();

            if (! $role) {
                $this->error("No existe un rol con nombre '{$roleOption}'. Roles disponibles: "
                    .Role::query()->pluck('name')->implode(', '));

                return self::FAILURE;
            }
        }

        $missingPermissions = $this->missingSupplierPermissions();
        $orphanPivots = $pruneOrphans ? $this->orphanPivotCounts() : [];
        $roleGaps = $role ? $this->missingRoleSlugs($role) : [];
        $orphanTotal = array_sum($orphanPivots);

        if ($missingPermissions === [] && $roleGaps === [] && $orphanTotal === 0) {
            $this->info('Nada que reparar: permisos completos, sin huecos de rol'.($pruneOrphans ? ' y sin pivotes huérfanos.' : '.'));

            return self::SUCCESS;
        }

        $this->newLine();
        $this->line('<fg=cyan;options=bold>Plan de reparación</>');

        foreach ($missingPermissions as $slug) {
            $this->line("  + crear permiso '{$slug}'");
        }

        if ($role && $roleGaps !== []) {
            $this->line("  + asignar a rol '{$role->name}': ".implode(', ', $roleGaps));
        }

        foreach ($orphanPivots as $table => $count) {
            if ($count > 0) {
                $this->line("  - eliminar {$count} fila(s) pivote huérfana(s) en {$table}");
            }
        }

        if (! $apply) {
            $this->newLine();
            $this->warn('SIMULACIÓN. Nada se escribió. Repite con --apply para ejecutar dentro de una transacción.');

            return self::SUCCESS;
        }

        try {
            DB::transaction(function () use ($missingPermissions, $role, $roleGaps, $pruneOrphans) {
                $this->createMissingPermissions($missingPermissions);

                if ($role && $roleGaps !== []) {
                    $this->grantRoleSlugs($role, $roleGaps);
                }

                if ($pruneOrphans) {
                    $this->deleteOrphanPivots();
                }
            });
        } catch (Throwable $e) {
            Log::error('suppliers:repair falló y se revirtió: '.$e->getMessage(), [
                'exception' => $e,
            ]);

            $this->error('ROLLBACK completo. No se aplicó ningún cambio.');
            $this->line(get_class($e).': '.$e->getMessage());

            return self::FAILURE;
        }

        return $this->verify($role, $pruneOrphans);
    }

    // ---------------------------------------------------------------------
    // Detección
    // ---------------------------------------------------------------------

    /**
     * @return array<int, string>
     */
    protected function missingSupplierPermissions(): array
    {
        if (! Schema::hasTable('permissions')) {
            return [];
        }

        $expected = collect(Permission::buildDefinitions())
            ->pluck('slug')
            ->filter(fn (string $slug) => str_starts_with($slug, 'suppliers.'))
            ->values();

        $existing = DB::table('permissions')
            ->where('slug', 'like', 'suppliers.%')
            ->pluck('slug');

        return $expected->diff($existing)->values()->all();
    }

    /**
     * @return array<int, string>
     */
    protected function missingRoleSlugs(Role $role): array
    {
        if (! Schema::hasTable('permissions')) {
            return [];
        }

        $assigned = $role->permissions()->pluck('slug')->all();

        return array_values(array_diff(['suppliers.view', 'suppliers.show'], $assigned));
    }

    /**
     * Filas pivote cuyo padre ya no existe (o cuya clave es nula).
     *
     * @return array<string, int>
     */
    protected function orphanPivotCounts(): array
    {
        $pivots = [
            'equipment_supplier' => ['supplier_id' => 'suppliers', 'equipment_id' => 'equipment'],
            'part_supplier' => ['supplier_id' => 'suppliers', 'part_id' => 'parts'],
        ];

        $counts = [];

        foreach ($pivots as $pivot => $references) {
            if (! Schema::hasTable($pivot)) {
                continue;
            }

            foreach ($references as $column => $parentTable) {
                if (! Schema::hasTable($parentTable) || ! Schema::hasColumn($pivot, $column)) {
                    continue;
                }

                $counts["{$pivot}.{$column}"] = DB::table($pivot)
                    ->leftJoin($parentTable, "{$parentTable}.id", '=', "{$pivot}.{$column}")
                    ->whereNull("{$parentTable}.id")
                    ->count();
            }
        }

        return $counts;
    }

    // ---------------------------------------------------------------------
    // Ejecución (dentro de DB::transaction del handle)
    // ---------------------------------------------------------------------

    /**
     * @param  array<int, string>  $slugs
     */
    protected function createMissingPermissions(array $slugs): void
    {
        if ($slugs === []) {
            return;
        }

        $definitions = collect(Permission::buildDefinitions())
            ->filter(fn (array $definition) => in_array($definition['slug'], $slugs, true));

        foreach ($definitions as $definition) {
            Permission::query()->create([
                'slug' => $definition['slug'],
                'name' => $definition['name'],
            ]);

            $this->line("  creado permiso '{$definition['slug']}'");
        }
    }

    /**
     * @param  array<int, string>  $slugs
     */
    protected function grantRoleSlugs(Role $role, array $slugs): void
    {
        $ids = DB::table('permissions')->whereIn('slug', $slugs)->pluck('id');

        if ($ids->isEmpty()) {
            return;
        }

        $role->permissions()->syncWithoutDetaching($ids->all());

        $this->line("  rol '{$role->name}': asignados ".$ids->count().' permiso(s)');
    }

    protected function deleteOrphanPivots(): void
    {
        foreach ([
            'equipment_supplier' => ['supplier_id' => 'suppliers', 'equipment_id' => 'equipment'],
            'part_supplier' => ['supplier_id' => 'suppliers', 'part_id' => 'parts'],
        ] as $pivot => $references) {
            if (! Schema::hasTable($pivot)) {
                continue;
            }

            foreach ($references as $column => $parentTable) {
                if (! Schema::hasTable($parentTable) || ! Schema::hasColumn($pivot, $column)) {
                    continue;
                }

                $orphanValues = DB::table($pivot)
                    ->leftJoin($parentTable, "{$parentTable}.id", '=', "{$pivot}.{$column}")
                    ->whereNull("{$parentTable}.id")
                    ->pluck("{$pivot}.{$column}")
                    ->unique()
                    ->values();

                $deleted = 0;

                foreach ($orphanValues as $value) {
                    $query = DB::table($pivot);

                    if ($value === null) {
                        $query->whereNull($column);
                    } else {
                        $query->where($column, $value);
                    }

                    $deleted += $query->delete();
                }

                if ($deleted > 0) {
                    $this->line("  {$pivot}: {$deleted} fila(s) eliminada(s) por {$column}");
                }
            }
        }
    }

    protected function verify(?Role $role, bool $pruneOrphans): int
    {
        $problems = [];

        $missing = $this->missingSupplierPermissions();

        if ($missing !== []) {
            $problems[] = 'permisos aún faltantes: '.implode(', ', $missing);
        }

        if ($role) {
            $gaps = $this->missingRoleSlugs($role);

            if ($gaps !== []) {
                $problems[] = "rol '{$role->name}' sin: ".implode(', ', $gaps);
            }
        }

        if ($pruneOrphans) {
            foreach ($this->orphanPivotCounts() as $key => $count) {
                if ($count > 0) {
                    $problems[] = "pivotes huérfanos restantes en {$key}: {$count}";
                }
            }
        }

        $this->newLine();

        if ($problems !== []) {
            $this->error('Transacción confirmada, pero la verificación encontró pendientes:');

            foreach ($problems as $problem) {
                $this->line(' - '.$problem);
            }

            return self::FAILURE;
        }

        $this->info('Reparación aplicada y verificada. Ahora ejecuta suppliers:doctor.');

        return self::SUCCESS;
    }
}
