<?php

namespace App\Console\Commands;

use App\Models\Document;
use App\Models\Equipment;
use App\Models\Part;
use App\Models\Person;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rastrea el origen de etiquetas vacías (name NULL o '') en las tablas que
 * alimentan los filtros de selección.
 *
 * Motivo: un registro con la columna título en NULL rompe el render de un
 * SelectFilter de Filament (TypeError en Select::isOptionDisabled()) y provoca
 * un 500 al abrir el listado. Este comando es de SOLO LECTURA: no corrige nada,
 * solo identifica los registros y, si existe bitácora, quién los creó.
 */
class HuntEmptyLabels extends Command
{
    protected $signature = 'labels:hunt
                            {--table= : Revisar solo una tabla (equipment, parts, suppliers, people, documents, users, roles)}
                            {--limit=20 : Máximo de registros a listar por tabla}';

    protected $description = 'Rastrea registros con etiqueta nula o vacía y su creador (solo lectura).';

    /**
     * Tablas que alimentan etiquetas de filtros y selects.
     *
     * @var array<string, array{model: class-string, column: string}>
     */
    protected array $targets = [
        'equipment' => ['model' => Equipment::class, 'column' => 'name'],
        'parts' => ['model' => Part::class, 'column' => 'name'],
        'suppliers' => ['model' => Supplier::class, 'column' => 'name'],
        'people' => ['model' => Person::class, 'column' => 'name'],
        'documents' => ['model' => Document::class, 'column' => 'name'],
        'users' => ['model' => User::class, 'column' => 'name'],
        'roles' => ['model' => Role::class, 'column' => 'name'],
    ];

    public function handle(): int
    {
        $only = $this->option('table');
        $limit = max(1, (int) $this->option('limit'));
        $targets = $this->targets;

        if (filled($only)) {
            if (! isset($targets[$only])) {
                $this->error("Tabla no soportada: {$only}. Opciones: ".implode(', ', array_keys($targets)));

                return self::FAILURE;
            }

            $targets = [$only => $targets[$only]];
        }

        $totalFound = 0;

        foreach ($targets as $table => $config) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $config['column'])) {
                $this->line("<fg=yellow>· {$table}: tabla o columna no disponible</>");

                continue;
            }

            $query = DB::table($table)->where(function ($inner) use ($config) {
                $inner->whereNull($config['column'])->orWhere($config['column'], '');
            });

            $count = (clone $query)->count();

            if ($count === 0) {
                $this->line("<fg=green>· {$table}.{$config['column']}: sin etiquetas vacías</>");

                continue;
            }

            $totalFound += $count;

            $rows = $query->orderBy('created_at')->limit($limit)->get(['id', 'created_at', 'updated_at']);
            $causers = $this->causersFor($config['model'], $rows->pluck('id')->all());

            $this->newLine();
            $this->line("<fg=red;options=bold>· {$table}.{$config['column']}: {$count} registro(s) sin etiqueta</>");

            $this->table(
                ['id', 'created_at', 'updated_at', 'creado por', 'detalle bitácora'],
                $rows->map(function ($row) use ($causers) {
                    $entry = $causers[$row->id] ?? null;

                    return [
                        $row->id,
                        (string) $row->created_at,
                        (string) $row->updated_at,
                        $entry['causer'] ?? 'sin registro',
                        $entry['description'] ?? '—',
                    ];
                })->all(),
            );
        }

        $this->newLine();

        if ($totalFound === 0) {
            $this->info('Sin etiquetas vacías: los SelectFilter no pueden romperse por esta causa.');

            return self::SUCCESS;
        }

        $this->warn("Total de registros sin etiqueta: {$totalFound}.");
        $this->line('El parche en App\\Filament\\Filters\\TextFilter ya evita el 500, pero conviene nombrar o archivar estos registros.');

        return self::SUCCESS;
    }

    /**
     * Busca en la bitácora quién creó cada registro.
     *
     * @param  class-string  $modelClass
     * @param  array<int, string>  $ids
     * @return array<string, array{causer: string, description: string}>
     */
    protected function causersFor(string $modelClass, array $ids): array
    {
        if ($ids === [] || ! Schema::hasTable('activity_log')) {
            return [];
        }

        $morphClass = (new $modelClass)->getMorphClass();

        $entries = DB::table('activity_log')
            ->where('subject_type', $morphClass)
            ->whereIn('subject_id', $ids)
            ->orderBy('created_at')
            ->get(['subject_id', 'causer_id', 'description', 'event']);

        if ($entries->isEmpty()) {
            return [];
        }

        $causerIds = $entries->pluck('causer_id')->filter()->unique()->values()->all();

        $userNames = $causerIds !== [] && Schema::hasTable('users')
            ? DB::table('users')->whereIn('id', $causerIds)->pluck('name', 'id')->all()
            : [];

        $result = [];

        foreach ($entries as $entry) {
            $isCreation = $entry->event === 'created';

            if (isset($result[$entry->subject_id]) && ! $isCreation) {
                continue;
            }

            $result[$entry->subject_id] = [
                'causer' => filled($entry->causer_id)
                    ? (string) ($userNames[$entry->causer_id] ?? $entry->causer_id)
                    : 'sistema/comando',
                'description' => mb_substr((string) $entry->description, 0, 80),
            ];
        }

        return $result;
    }
}
