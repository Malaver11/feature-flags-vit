<?php

namespace App\Http\Controllers;

use App\Models\Application;
use App\Models\Environment;
use App\Models\ErrorReport;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reporte de errores del portal: fallos internos y llamadas rechazadas de los
 * sistemas conectados (ver ErrorReport). Lista con filtros, marcar resuelto y
 * exportar (CSV, o versión para imprimir / guardar como PDF).
 */
class ErrorReportController extends Controller
{
    /**
     * Nombres de los ambientes ("production" => "Producción"), una consulta por petición.
     *
     * @var Collection<string, string>|null
     */
    private ?Collection $environmentNames = null;

    /**
     * GET /errors?state=open&source=api&application=tienda&environment=production&from=...&to=...&search=token
     */
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', ErrorReport::class);

        $filters = $this->filters($request);
        $user = $request->user();

        $reports = $this->query($filters, $user)
            ->with(['application:id,key,name,deleted_at', 'user:id,name', 'resolvedBy:id,name'])
            ->paginate(15)
            ->withQueryString()
            ->through(fn (ErrorReport $report) => $this->row($report) + [
                'exception' => $report->exception,
                'file' => $report->file,
                'line' => $report->line,
                'trace' => $report->trace,
                'description' => $report->description,
                'last_seen_ago' => $report->last_seen_at->diffForHumans(),
                'can_resolve' => $user->can('resolve', $report),
            ]);

        $visible = $this->query(['state' => 'all'], $user);

        return Inertia::render('errors/Index', [
            'reports' => $reports,
            'filters' => (object) $filters,
            'totals' => [
                'open' => (clone $visible)->whereNull('resolved_at')->count(),
                'last_day' => (clone $visible)->whereNull('resolved_at')->where('last_seen_at', '>=', now()->subDay())->count(),
            ],
            // false = solo ve los problemas que reportó (Release Manager y Viewer).
            'seesAll' => $user->can('viewAll', ErrorReport::class),
            'options' => [
                'applications' => Application::withTrashed()->orderBy('name')->get()
                    ->map(fn (Application $app) => ['key' => $app->key, 'name' => $app->displayName()])
                    ->values(),
                'environments' => Environment::orderBy('sort_order')->get(['key', 'name']),
            ],
            'keepDays' => ErrorReport::KEEP_DAYS,
        ]);
    }

    /** POST /errors: una persona reporta un problema. */
    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', ErrorReport::class);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'description' => ['required', 'string', 'max:5000'],
            'application' => ['nullable', 'string', 'exists:applications,key'],
            'environment' => ['nullable', 'string', 'exists:environments,key'],
            'url' => ['nullable', 'string', 'max:500'],
        ], attributes: [
            'title' => 'título',
            'description' => 'qué pasó',
            'url' => 'dónde pasó',
        ]);

        ErrorReport::report($request->user(), [
            'title' => $data['title'],
            'description' => $data['description'],
            'application_id' => isset($data['application']) ? Application::where('key', $data['application'])->value('id') : null,
            'environment_key' => $data['environment'] ?? null,
            'url' => $data['url'] ?? null,
        ], $request->ip());

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Problema reportado. Lo verán el Admin y los Developer.']);

        return back();
    }

    public function resolve(Request $request, ErrorReport $errorReport): RedirectResponse
    {
        Gate::authorize('resolve', $errorReport);

        $errorReport->forceFill(['resolved_at' => now(), 'resolved_by' => $request->user()->id])->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Marcado como resuelto. Si vuelve a pasar, aparecerá otra vez.']);

        return back();
    }

    public function reopen(ErrorReport $errorReport): RedirectResponse
    {
        Gate::authorize('resolve', $errorReport);

        $errorReport->forceFill(['resolved_at' => null, 'resolved_by' => null])->save();

        return back();
    }

    /** Resolver de una vez todos los abiertos que cumplen los filtros. */
    public function resolveAll(Request $request): RedirectResponse
    {
        Gate::authorize('viewAll', ErrorReport::class);

        $count = $this->query([...$this->filters($request), 'state' => 'open'], $request->user())
            ->update(['resolved_at' => now(), 'resolved_by' => $request->user()->id]);

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$count} error(es) marcados como resueltos."]);

        return back();
    }

    /** GET /errors/export?...: los mismos filtros, en CSV (se abre en Excel). */
    public function export(Request $request): StreamedResponse
    {
        Gate::authorize('viewAny', ErrorReport::class);

        $query = $this->query($this->filters($request), $request->user())->with(['application', 'user:id,name', 'resolvedBy:id,name']);

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF"); // BOM: Excel abre bien las tildes
            fputcsv($out, ['Tipo', 'Código', 'Mensaje', 'Detalle', 'Aplicación', 'Ambiente', 'Veces', 'Primera vez', 'Última vez', 'Estado', 'Dirección', 'Archivo', 'Usuario', 'IP'], escape: '');
            foreach ($query->lazy() as $report) {
                $row = $this->row($report);
                fputcsv($out, [
                    $row['source_label'], $row['status_code'], $row['message'], $report->description, $row['application'], $row['environment'],
                    $row['occurrences'], $row['first_seen_at'], $row['last_seen_at'],
                    $row['resolved_at'] ? "Resuelto ({$row['resolved_at']}, {$row['resolved_by']})" : 'Abierto',
                    $row['url'], $report->file ? "{$report->file}:{$report->line}" : '', $row['user'], $row['ip_address'],
                ], escape: '');
            }
            fclose($out);
        }, 'reporte-errores-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** GET /errors/print?...: página limpia para imprimir o "Guardar como PDF". */
    public function print(Request $request): View
    {
        Gate::authorize('viewAny', ErrorReport::class);

        $filters = $this->filters($request);
        $reports = $this->query($filters, $request->user())->with(['application', 'user:id,name', 'resolvedBy:id,name'])->limit(500)->get();

        return view('errors-report.print', [
            'rows' => $reports->map(fn (ErrorReport $report) => $this->row($report) + ['file' => $report->file ? "{$report->file}:{$report->line}" : null]),
            'filters' => $this->describeFilters($filters),
            'generatedAt' => now()->format('Y-m-d H:i'),
            'generatedBy' => $request->user()->name,
            'truncated' => $reports->count() === 500,
        ]);
    }

    /**
     * @return array<string, string|null>
     */
    private function filters(Request $request): array
    {
        return $request->validate([
            'state' => ['nullable', 'in:open,resolved,all'],
            'source' => ['nullable', 'in:portal,api,manual'],
            'application' => ['nullable', 'string'],
            'environment' => ['nullable', 'string'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
    }

    /**
     * @param  array<string, string|null>  $filters
     * @return Builder<ErrorReport>
     */
    private function query(array $filters, User $user): Builder
    {
        $state = $filters['state'] ?? 'open'; // por defecto, lo que falta por resolver

        return ErrorReport::query()
            // Release Manager y Viewer: solo los problemas que reportaron ellos.
            ->unless($user->can('viewAll', ErrorReport::class), fn (Builder $q) => $q
                ->where('source', ErrorReport::SOURCE_MANUAL)
                ->where('user_id', $user->id))
            ->when($state === 'open', fn (Builder $q) => $q->whereNull('resolved_at'))
            ->when($state === 'resolved', fn (Builder $q) => $q->whereNotNull('resolved_at'))
            ->when($filters['source'] ?? null, fn (Builder $q, $source) => $q->where('source', $source))
            ->when($filters['application'] ?? null, fn (Builder $q, $key) => $q->whereHas(
                'application', fn (Builder $app) => $app->withTrashed()->where('key', $key),
            ))
            ->when($filters['environment'] ?? null, fn (Builder $q, $key) => $q->where('environment_key', $key))
            ->when($filters['from'] ?? null, fn (Builder $q, $from) => $q->whereDate('last_seen_at', '>=', $from))
            ->when($filters['to'] ?? null, fn (Builder $q, $to) => $q->whereDate('first_seen_at', '<=', $to))
            ->when($filters['search'] ?? null, fn (Builder $q, $search) => $q->where(fn (Builder $q) => $q
                ->whereLike('message', "%{$search}%")
                ->orWhereLike('url', "%{$search}%")
                ->orWhereLike('exception', "%{$search}%")))
            ->latest('last_seen_at')
            ->latest('id');
    }

    /**
     * Datos comunes a la pantalla, el CSV y la versión para imprimir.
     *
     * @return array<string, mixed>
     */
    private function row(ErrorReport $report): array
    {
        $environments = $this->environmentNames ??= Environment::pluck('name', 'key');

        return [
            'id' => $report->id,
            'source' => $report->source,
            'source_label' => $report->sourceLabel(),
            'status_code' => $report->status_code,
            'message' => $report->message,
            'application' => $report->application?->displayName(),
            'environment' => $report->environment_key ? ($environments[$report->environment_key] ?? $report->environment_key) : null,
            'occurrences' => $report->occurrences,
            'first_seen_at' => $report->first_seen_at->format('Y-m-d H:i:s'),
            'last_seen_at' => $report->last_seen_at->format('Y-m-d H:i:s'),
            'resolved_at' => $report->resolved_at?->format('Y-m-d H:i'),
            'resolved_by' => $report->resolvedBy?->name,
            'method' => $report->method,
            'url' => $report->url,
            'user' => $report->user?->name,
            'ip_address' => $report->ip_address,
        ];
    }

    /**
     * "Estado: abiertos · Aplicación: tienda" para la cabecera de la versión impresa.
     *
     * @param  array<string, string|null>  $filters
     */
    private function describeFilters(array $filters): string
    {
        $labels = [
            'state' => ['open' => 'abiertos', 'resolved' => 'resueltos', 'all' => 'todos'][$filters['state'] ?? 'open'],
            'source' => isset($filters['source'])
                ? ['portal' => 'fallos del portal', 'api' => 'sistemas conectados', 'manual' => 'reportados por usuarios'][$filters['source']]
                : null,
            'application' => $filters['application'] ?? null,
            'environment' => $filters['environment'] ?? null,
            'from' => $filters['from'] ?? null,
            'to' => $filters['to'] ?? null,
            'search' => $filters['search'] ?? null,
        ];
        $names = ['state' => 'Estado', 'source' => 'Tipo', 'application' => 'Aplicación', 'environment' => 'Ambiente', 'from' => 'Desde', 'to' => 'Hasta', 'search' => 'Texto'];

        return collect($labels)->filter()->map(fn ($value, $key) => "{$names[$key]}: {$value}")->implode(' · ');
    }
}
