{{-- Reporte de errores para imprimir o "Guardar como PDF" (ErrorReportController@print). --}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Reporte de errores · {{ config('app.name') }}</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 24px; font-family: system-ui, "Segoe UI", Roboto, sans-serif; color: #1a2233; font-size: 12px; }
        header { display: flex; align-items: center; gap: 12px; border-bottom: 2px solid #1e3a6e; padding-bottom: 12px; margin-bottom: 16px; }
        header img { height: 40px; }
        h1 { margin: 0; font-size: 18px; color: #1e3a6e; }
        .meta { color: #59636e; margin: 2px 0 0; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #d8dee4; padding: 5px 6px; text-align: left; vertical-align: top; }
        th { background: #eef2f8; }
        td.num { text-align: right; white-space: nowrap; }
        .muted { color: #59636e; }
        .badge { display: inline-block; padding: 1px 6px; border-radius: 9px; font-size: 11px; background: #fde2e2; color: #9b1c1c; }
        .badge.api { background: #fef3c7; color: #92400e; }
        .ok { color: #166534; }
        .actions { margin-bottom: 16px; }
        .actions button { font: inherit; padding: 6px 12px; border-radius: 6px; border: 1px solid #1e3a6e; background: #1e3a6e; color: #fff; cursor: pointer; }
        @media print { .actions { display: none; } body { margin: 0; } tr { break-inside: avoid; } }
    </style>
</head>
<body>
    <div class="actions">
        <button type="button" onclick="window.print()">Imprimir / Guardar como PDF</button>
    </div>

    <header>
        <img src="{{ asset('images/vit-logo.png') }}" alt="VIT">
        <div>
            <h1>Reporte de errores — {{ config('app.name') }}</h1>
            <p class="meta">Generado el {{ $generatedAt }} por {{ $generatedBy }} · {{ count($rows) }} error(es) · {{ $filters }}</p>
        </div>
    </header>

    @if ($truncated)
        <p class="muted">Se muestran los 500 más recientes. Para todos, usa "Exportar CSV".</p>
    @endif

    @if (count($rows) === 0)
        <p class="ok">No hay errores con estos filtros.</p>
    @else
        <table>
            <thead>
                <tr>
                    <th>Tipo</th>
                    <th>Código</th>
                    <th>Mensaje</th>
                    <th>Aplicación / ambiente</th>
                    <th>Veces</th>
                    <th>Primera / última vez</th>
                    <th>Estado</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $row)
                    <tr>
                        <td><span class="badge {{ $row['source'] }}">{{ $row['source_label'] }}</span></td>
                        <td class="num">{{ $row['status_code'] }}</td>
                        <td>
                            {{ $row['message'] }}
                            @if ($row['url'])<div class="muted">{{ $row['method'] }} {{ $row['url'] }}</div>@endif
                            @if ($row['file'])<div class="muted">{{ $row['file'] }}</div>@endif
                        </td>
                        <td>{{ $row['application'] ?? '—' }}@if ($row['environment']) · {{ $row['environment'] }}@endif</td>
                        <td class="num">{{ $row['occurrences'] }}</td>
                        <td class="num">{{ $row['first_seen_at'] }}<br>{{ $row['last_seen_at'] }}</td>
                        <td>
                            @if ($row['resolved_at'])
                                <span class="ok">Resuelto</span><div class="muted">{{ $row['resolved_at'] }} · {{ $row['resolved_by'] }}</div>
                            @else
                                Abierto
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</body>
</html>
