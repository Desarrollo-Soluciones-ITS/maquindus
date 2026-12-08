<?php

namespace App\Console\Commands;

use App\Models\Permission;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Diagnóstico de SOLO LECTURA del módulo Proveedores.
 *
 * Objetivo: explicar el 500 que ocurre en producción al abrir el listado de
 * proveedores y que no se reproduce en local. No escribe nada: ni datos, ni
 * archivos, ni cachés.
 *
 * Uso:
 *   php artisan suppliers:doctor
 *   php artisan suppliers:doctor --json
 */
class SuppliersDoctor extends Command
{
    protected $signature = 'suppliers:doctor
                            {--json : Emitir el informe completo en JSON}
                            {--rows=50 : Cantidad de proveedores a simular en el render del listado}
                            {--render : Ejecutar un GET interno al listado y reportar el status real}
                            {--user= : Email del usuario con el que simular el GET (por defecto, uno con suppliers.view)}
                            {--log=0 : Mostrar las últimas N entradas ERROR de storage/logs/laravel.log}';

    protected $description = 'Diagnóstico de solo lectura del módulo Proveedores (falla 500 en el listado).';

    /** @var array<int, array{check: string, status: string, detail: string}> */
    protected array $results = [];

    public function handle(): int
    {
        $this->section('Entorno');
        $this->guard('Entorno de aplicación', fn () => sprintf(
            'env=%s debug=%s php=%s laravel=%s tz=%s',
            config('app.env'),
            config('app.debug') ? 'true' : 'false',
            PHP_VERSION,
            app()->version(),
            config('app.timezone'),
        ));

        $this->guard('Conexión de base de datos', function () {
            $driver = DB::connection()->getDriverName();
            $database = DB::connection()->getDatabaseName();
            DB::select('select 1');

            return sprintf('%s / %s', $driver, $database);
        });

        $this->guard('Caché, sesión y colas', fn () => sprintf(
            'cache=%s session=%s queue=%s',
            config('cache.default'),
            config('session.driver'),
            config('queue.default'),
        ));

        $this->section('Versiones instaladas vs declaradas');
        $this->guard('filament/filament', fn () => $this->versionReport('filament/filament'));
        $this->guard('livewire/livewire', fn () => $this->versionReport('livewire/livewire'));

        $this->section('Cachés compiladas (riesgo de código viejo)');
        $this->guard('bootstrap/cache/config.php', fn () => $this->cacheReport('bootstrap/cache/config.php'));
        $this->guard('bootstrap/cache/routes-v7.php', fn () => $this->cacheReport('bootstrap/cache/routes-v7.php'));
        $this->guard('Caché de componentes Filament', fn () => $this->filamentCacheReport());

        $this->sectionSchema();
        $this->sectionPermissions();
        $this->sectionData();
        $this->sectionRender();
        $this->sectionLog();
        $this->sectionHttp();

        return $this->renderReport();
    }

    // ---------------------------------------------------------------------
    // Secciones del informe
    // ---------------------------------------------------------------------

    protected function sectionSchema(): void
    {
        $this->section('Esquema requerido por el listado');

        $this->guard('Tablas', function () {
            $tables = [
                'suppliers',
                'equipment_supplier',
                'part_supplier',
                'equipment',
                'parts',
                'countries',
                'documents',
                'files',
                'permissions',
                'roles',
                'permission_role',
                'users',
            ];

            $missing = array_values(array_filter($tables, fn ($table) => ! Schema::hasTable($table)));

            return $missing === []
                ? 'todas presentes ('.count($tables).')'
                : 'FALTAN: '.implode(', ', $missing);
        });

        $this->guard('Columnas de suppliers', function () {
            $columns = [
                'id',
                'rif',
                'name',
                'email',
                'phone',
                'about',
                'address',
                'country_id',
                'state_id',
                'city_id',
                'contact_name',
                'contact_position',
                'contact_phone',
                'deleted_at',
                'created_at',
                'updated_at',
            ];

            $missing = array_values(array_filter($columns, fn ($column) => ! Schema::hasColumn('suppliers', $column)));

            return $missing === []
                ? 'todas presentes ('.count($columns).')'
                : 'FALTAN: '.implode(', ', $missing);
        });

        $this->guard('Columnas de pivotes', function () {
            $problems = [];

            foreach ([
                'equipment_supplier' => ['equipment_id', 'supplier_id'],
                'part_supplier' => ['part_id', 'supplier_id'],
            ] as $table => $columns) {
                if (! Schema::hasTable($table)) {
                    $problems[] = "{$table} no existe";

                    continue;
                }

                foreach ($columns as $column) {
                    if (! Schema::hasColumn($table, $column)) {
                        $problems[] = "{$table}.{$column} falta";
                    }
                }
            }

            return $problems === [] ? 'pivotes correctos' : implode('; ', $problems);
        });
    }

    protected function sectionPermissions(): void
    {
        $this->section('Permisos del módulo');

        $this->guard('Slugs suppliers.* en tabla permissions', function () {
            if (! Schema::hasTable('permissions')) {
                return 'tabla permissions no existe';
            }

            $expected = collect(Permission::buildDefinitions())
                ->pluck('slug')
                ->filter(fn (string $slug) => str_starts_with($slug, 'suppliers.'))
                ->values();

            $existing = DB::table('permissions')
                ->where('slug', 'like', 'suppliers.%')
                ->pluck('slug');

            $missing = $expected->diff($existing)->values();

            return sprintf(
                'esperados=%d existentes=%d%s',
                $expected->count(),
                $existing->count(),
                $missing->isEmpty() ? '' : ' FALTAN: '.$missing->implode(', '),
            );
        });

        $this->guard('Cobertura por rol', function () {
            if (! Schema::hasTable('roles') || ! Schema::hasTable('permission_role')) {
                return 'tablas de roles no disponibles';
            }

            $rows = DB::table('roles')
                ->leftJoin('permission_role', 'permission_role.role_id', '=', 'roles.id')
                ->leftJoin('permissions', 'permissions.id', '=', 'permission_role.permission_id')
                ->groupBy('roles.id', 'roles.name')
                ->selectRaw('roles.name as role_name, count(permissions.id) as total')
                ->selectRaw("sum(case when permissions.slug = 'suppliers.view' then 1 else 0 end) as suppliers_view")
                ->orderBy('roles.name')
                ->get();

            if ($rows->isEmpty()) {
                return 'no hay roles';
            }

            return $rows->map(fn ($row) => sprintf(
                '%s: permisos=%d suppliers.view=%s',
                $row->role_name,
                (int) $row->total,
                ((int) $row->suppliers_view) > 0 ? 'si' : 'NO',
            ))->implode(' | ');
        });

        $this->guard('Usuarios sin rol', function () {
            if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'role_id')) {
                return 'columna users.role_id no disponible';
            }

            return sprintf(
                'usuarios=%d sin_rol=%d',
                DB::table('users')->count(),
                DB::table('users')->whereNull('role_id')->count(),
            );
        });
    }

    protected function sectionData(): void
    {
        $this->section('Datos del listado');

        $this->guard('Conteo de proveedores', function () {
            $total = DB::table('suppliers')->count();
            $archivados = Schema::hasColumn('suppliers', 'deleted_at')
                ? DB::table('suppliers')->whereNotNull('deleted_at')->count()
                : 0;

            return sprintf('total=%d archivados=%d activos=%d', $total, $archivados, $total - $archivados);
        });

        $this->guard('Proveedores sin nombre', fn () => sprintf(
            'sin_nombre=%d',
            DB::table('suppliers')
                ->where(fn ($query) => $query->whereNull('name')->orWhere('name', ''))
                ->count(),
        ));

        $this->guard('Etiquetas de filtro nulas o vacías', function () {
            $targets = [
                'equipment' => 'name',
                'parts' => 'name',
                'suppliers' => 'name',
                'people' => 'name',
                'documents' => 'name',
                'users' => 'name',
                'roles' => 'name',
            ];

            $problems = [];

            foreach ($targets as $table => $column) {
                if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                    continue;
                }

                $count = DB::table($table)
                    ->where(fn ($query) => $query->whereNull($column)->orWhere($column, ''))
                    ->count();

                if ($count > 0) {
                    $problems[] = "{$table}.{$column}={$count}";
                }
            }

            return $problems === []
                ? 'ninguna'
                : 'FALLA: '.implode(' ', $problems).' (usar labels:hunt para rastrear el origen)';
        });

        $this->guard('Pivotes huérfanos (supplier_id inexistente)', function () {
            $parts = [];

            if (Schema::hasTable('equipment_supplier') && Schema::hasTable('suppliers')) {
                $parts[] = 'equipment_supplier='.DB::table('equipment_supplier')
                    ->leftJoin('suppliers', 'suppliers.id', '=', 'equipment_supplier.supplier_id')
                    ->whereNull('suppliers.id')
                    ->count();
            }

            if (Schema::hasTable('part_supplier') && Schema::hasTable('suppliers')) {
                $parts[] = 'part_supplier='.DB::table('part_supplier')
                    ->leftJoin('suppliers', 'suppliers.id', '=', 'part_supplier.supplier_id')
                    ->whereNull('suppliers.id')
                    ->count();
            }

            return $parts === [] ? 'pivotes no disponibles' : implode(' ', $parts);
        });
    }

    protected function sectionRender(): void
    {
        $this->section('Simulación del render (mismas consultas del listado)');

        $this->guard('Consulta base del listado', function () {
            $suppliers = Supplier::query()
                ->with(['equipment', 'parts'])
                ->orderByDesc('created_at')
                ->limit((int) $this->option('rows'))
                ->get();

            return sprintf(
                'filas=%d equipos=%d repuestos=%d',
                $suppliers->count(),
                $suppliers->sum(fn ($supplier) => $supplier->equipment->count()),
                $suppliers->sum(fn ($supplier) => $supplier->parts->count()),
            );
        });

        $this->guard('Filtros de texto', function () {
            $out = [];

            foreach (['name', 'email', 'phone'] as $column) {
                $out[] = sprintf('%s=%d', $column, Supplier::query()
                    ->select($column)
                    ->distinct()
                    ->whereNotNull($column)
                    ->orderBy($column)
                    ->pluck($column, $column)
                    ->count());
            }

            return implode(' ', $out);
        });

        $this->guard('Filtros por relación', fn () => sprintf(
            'equipment=%d parts=%d',
            Supplier::query()->whereHas('equipment')->count(),
            Supplier::query()->whereHas('parts')->count(),
        ));

        $this->guard('Filtro de archivados', fn () => sprintf(
            'con_archivados=%d solo_archivados=%d',
            Supplier::withTrashed()->count(),
            Supplier::onlyTrashed()->count(),
        ));

        $this->guard('Acción "Ver en carpeta" (evaluada por fila)', function () {
            $withFile = 0;

            Supplier::query()->limit((int) $this->option('rows'))->get()
                ->each(function (Supplier $supplier) use (&$withFile) {
                    $document = $supplier->documents()->with('current')->latest('created_at')->first();

                    if (filled($document?->current?->path)) {
                        $withFile++;
                    }
                });

            return 'con_ruta='.$withFile;
        });
    }

    protected function sectionLog(): void
    {
        $limit = (int) $this->option('log');

        if ($limit <= 0) {
            return;
        }

        $this->section('Últimas entradas ERROR del log');

        $this->guard('storage/logs/laravel.log', function () use ($limit) {
            $path = storage_path('logs/laravel.log');

            if (! is_file($path)) {
                return 'no existe';
            }

            if (! is_readable($path)) {
                return 'no legible por el usuario que ejecuta el proceso';
            }

            $handle = fopen($path, 'r');

            if ($handle === false) {
                return 'no se pudo abrir';
            }

            $read = min((int) filesize($path), 2 * 1024 * 1024);
            fseek($handle, -$read, SEEK_END);
            $tail = (string) fread($handle, $read);
            fclose($handle);

            $errors = array_values(array_filter(
                preg_split('/\R/', $tail) ?: [],
                fn (string $line) => str_contains($line, '.ERROR'),
            ));

            $errors = array_slice($errors, -$limit);

            if ($errors === []) {
                return 'sin líneas .ERROR en los últimos 2 MB';
            }

            $this->newLine();

            foreach ($errors as $line) {
                $this->line('   <fg=red>'.mb_substr(trim($line), 0, 500).'</>');
            }

            return count($errors).' entrada(s) encontradas';
        });
    }

    /**
     * Ejecuta un GET real contra el listado usando el kernel HTTP de la app.
     * Con el manejador de excepciones sustituido, cualquier error se propaga
     * a la consola en lugar de convertirse en una página 500 muda.
     */
    protected function sectionHttp(): void
    {
        if (! $this->option('render')) {
            return;
        }

        $this->section('Render HTTP interno del listado');

        $this->guard('GET del listado', function () {
            $user = $this->resolveDoctorUser();

            if (! $user) {
                return 'FALLA: no hay usuarios para simular';
            }

            Auth::login($user);

            $url = route('filament.dashboard.resources.suppliers.index');
            $request = Request::create($url, 'GET');
            $request->setLaravelSession(app('session.store'));

            $originalHandler = app(ExceptionHandler::class);

            app()->instance(ExceptionHandler::class, new class implements ExceptionHandler
            {
                public function report(Throwable $e) {}

                public function shouldReport(Throwable $e)
                {
                    return false;
                }

                public function render($request, Throwable $e)
                {
                    throw $e;
                }

                public function renderForConsole($output, Throwable $e)
                {
                    throw $e;
                }
            });

            try {
                $status = app(HttpKernel::class)->handle($request)->getStatusCode();
            } finally {
                app()->instance(ExceptionHandler::class, $originalHandler);
            }

            $detail = sprintf(
                'usuario=%s rol=%s status=%d',
                $user->email,
                $user->role?->name ?? 'sin rol',
                $status,
            );

            return $status >= 400 ? 'FALLA: '.$detail : $detail;
        });
    }

    protected function resolveDoctorUser(): ?User
    {
        $email = $this->option('user');

        if (filled($email)) {
            return User::query()->where('email', $email)->first();
        }

        $withAccess = User::query()
            ->whereHas('role.permissions', fn ($query) => $query->where('slug', 'suppliers.view'))
            ->first();

        return $withAccess ?? User::query()->first();
    }

    // ---------------------------------------------------------------------
    // Utilidades
    // ---------------------------------------------------------------------

    protected function section(string $title): void
    {
        if (! $this->option('json')) {
            $this->newLine();
            $this->line('<fg=cyan;options=bold>── '.$title.'</>');
        }
    }

    /**
     * Ejecuta una comprobación. Cualquier excepción se reporta con la clase,
     * el mensaje y la primera línea del proyecto en el stack: eso es lo que
     * suele faltar cuando el log de producción solo muestra "Server Error".
     */
    protected function guard(string $check, callable $probe): void
    {
        try {
            $detail = (string) ($probe() ?? '');
            $this->results[] = [
                'check' => $check,
                'status' => str_starts_with($detail, 'FALLA:') ? 'FAIL' : 'OK',
                'detail' => $detail,
            ];
        } catch (Throwable $e) {
            $httpStatus = $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                ? ' [HTTP '.$e->getStatusCode().']'
                : '';

            $this->results[] = [
                'check' => $check,
                'status' => 'CRASH',
                'detail' => get_class($e).$httpStatus.': '.($e->getMessage() ?: '(sin mensaje)').' @ '.$this->firstAppFrame($e),
            ];
        }

        $last = $this->results[array_key_last($this->results)];

        if (! $this->option('json')) {
            $tag = match ($last['status']) {
                'OK' => '<fg=green>OK</>',
                'FAIL' => '<fg=red>FALLA</>',
                default => '<fg=red>CRASH</>',
            };

            $this->line(sprintf('  %-12s %s — %s', $tag, $last['check'], $last['detail']));
        }
    }

    protected function firstAppFrame(Throwable $e): string
    {
        $root = base_path().DIRECTORY_SEPARATOR;

        foreach ($e->getTrace() as $frame) {
            $file = $frame['file'] ?? null;

            if ($file && $file === __FILE__) {
                continue;
            }

            if ($file && str_starts_with($file, $root) && ! str_contains($file, 'vendor')) {
                return str_replace($root, '', $file).':'.($frame['line'] ?? '?');
            }
        }

        return basename($e->getFile()).':'.$e->getLine();
    }

    /**
     * Compara la versión realmente instalada en vendor/ con la congelada en
     * composer.lock. Si no coinciden, producción está corriendo código distinto
     * al del repositorio (causa típica de 500 que no se reproduce en local).
     */
    protected function versionReport(string $package): string
    {
        $installed = class_exists(\Composer\InstalledVersions::class)
            && \Composer\InstalledVersions::isInstalled($package)
                ? \Composer\InstalledVersions::getPrettyVersion($package)
                : 'no instalado';

        $locked = 'sin lock';

        $lockPath = base_path('composer.lock');

        if (is_file($lockPath)) {
            $lock = json_decode((string) file_get_contents($lockPath), true) ?: [];
            $packages = array_merge($lock['packages'] ?? [], $lock['packages-dev'] ?? []);

            foreach ($packages as $entry) {
                if (($entry['name'] ?? null) === $package) {
                    $locked = (string) ($entry['version'] ?? 'desconocida');
                    break;
                }
            }
        }

        $drift = $locked !== 'sin lock'
            && $installed !== 'no instalado'
            && ltrim((string) $locked, 'v') !== ltrim((string) $installed, 'v')
                ? ' ← DESINCRONIZADO (vendor distinto al lock)'
                : '';

        return sprintf('instalado=%s lock=%s%s', $installed, $locked, $drift);
    }

    protected function cacheReport(string $relativePath): string
    {
        $path = base_path($relativePath);

        if (! is_file($path)) {
            return 'no existe (sin caché compilada)';
        }

        return sprintf('existe, modificada hace %s', now()->diffForHumans(
            \Carbon\Carbon::createFromTimestamp(filemtime($path)),
            ['syntax' => \Carbon\Carbon::DIFF_ABSOLUTE],
        ));
    }

    protected function filamentCacheReport(): string
    {
        $path = base_path('bootstrap/cache/filament');

        if (! is_dir($path)) {
            return 'no existe (sin caché de componentes)';
        }

        return 'existe (revisar frescura con filament:optimize)';
    }

    protected function renderReport(): int
    {
        $failures = array_values(array_filter($this->results, fn ($row) => $row['status'] !== 'OK'));

        if ($this->option('json')) {
            $this->line(json_encode([
                'env' => config('app.env'),
                'failures' => count($failures),
                'results' => $this->results,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return $failures === [] ? self::SUCCESS : self::FAILURE;
        }

        $this->newLine();

        if ($failures === []) {
            $this->info('Sin fallas en las comprobaciones. El 500 no proviene de esquema, permisos ni consultas del listado.');
            $this->line('Siguiente paso: revisar storage/logs/laravel.log (última entrada ERROR) y las cachés compiladas.');

            return self::SUCCESS;
        }

        $this->error(sprintf('%d comprobación(es) con falla:', count($failures)));

        foreach ($failures as $failure) {
            $this->line(' - '.$failure['check'].' → '.$failure['detail']);
        }

        return self::FAILURE;
    }
}
