<?php

namespace FlagsPortal\Client;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Textos de los cortes programados que anuncia el portal:
 *
 *   «Módulo Pedidos» no estará disponible hoy de 9:00 a 13:00.   (banner, antes del corte)
 *   Vuelve a estar disponible hoy a las 13:00.                    ("Función no disponible", durante)
 *
 * El texto se arma en PHP con la zona horaria del sistema (APP_TIMEZONE), y en el
 * navegador un pequeño script lo vuelve a escribir con la hora del usuario: así
 * se ve bien aunque el sistema esté en UTC.
 */
class Notices
{
    /**
     * Banner para el final del <body>, con un aviso por corte. Los que se apagan y
     * vuelven a la vez (un mantenimiento de todo el sistema) van juntos en uno:
     * "«Pedidos» y «Clientes» no estarán disponibles…". El usuario lo puede cerrar y
     * no vuelve a salir para ese corte (se recuerda en el navegador).
     *
     * @param  list<array{key: string, name: string, off_from: CarbonInterface, back_at: CarbonInterface|null}>  $upcoming
     */
    public static function banner(array $upcoming): string
    {
        $groups = [];
        foreach ($upcoming as $notice) {
            $groups[$notice['off_from']->toIso8601String().'|'.$notice['back_at']?->toIso8601String()][] = $notice;
        }

        $items = '';
        foreach ($groups as $group) {
            $names = array_column($group, 'name');
            $off = $group[0]['off_from'];
            $back = $group[0]['back_at'];
            $id = e(implode(',', array_column($group, 'key')).'|'.$off->toIso8601String());
            $items .= '<div class="flags-notice" data-flags-id="'.$id.'">'
                .'<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/><path d="M3.26 15.33A1 1 0 0 0 4 17h16a1 1 0 0 0 .74-1.67C19.41 13.96 18 12.5 18 8A6 6 0 0 0 6 8c0 4.5-1.41 5.96-2.74 7.33"/></svg>'
                .'<span '.self::dataAttributes('window', $names, $off, $back).'>'
                .e(self::window($names, $off, $back)).'</span>'
                .'<button type="button" data-flags-close aria-label="Cerrar aviso">&times;</button></div>';
        }

        return <<<HTML
            <div id="flags-notices" role="status">{$items}</div>
            <style>
              #flags-notices { position:fixed; left:50%; bottom:16px; transform:translateX(-50%); z-index:2147483000;
                width:max-content; max-width:calc(100% - 32px); display:grid; gap:8px;
                font:14px/1.4 system-ui, "Segoe UI", Roboto, sans-serif; }
              #flags-notices .flags-notice { display:flex; align-items:center; gap:10px; padding:10px 12px 10px 14px;
                border-radius:10px; border:1px solid #f5d38a; background:#fef3c7; color:#78350f; box-shadow:0 4px 16px rgba(0,0,0,.12); }
              #flags-notices svg { flex-shrink:0; }
              #flags-notices button { margin-left:auto; border:0; background:none; color:inherit; font-size:20px;
                line-height:1; cursor:pointer; padding:0 4px; }
              @media (prefers-color-scheme: dark) {
                #flags-notices .flags-notice { border-color:#78510f; background:#3a2a0a; color:#fde68a; }
              }
            </style>
            HTML.self::script();
    }

    /**
     * «X» no estará disponible hoy de 9:00 a 13:00.
     * «X» y «Y» no estarán disponibles hoy de 9:00 a 13:00.
     *
     * @param  list<string>  $names
     */
    public static function window(array $names, CarbonInterface $off, ?CarbonInterface $back): string
    {
        $subject = self::subject($names);
        $off = self::local($off);

        if ($back === null) {
            return "{$subject} a partir de ".self::when($off).'.';
        }

        $back = self::local($back);

        return $off->isSameDay($back)
            ? "{$subject} ".self::day($off)." de {$off->format('G:i')} a {$back->format('G:i')}."
            : "{$subject} desde ".self::when($off).' hasta '.self::when($back).'.';
    }

    /**
     * "«A» no estará disponible" o "«A», «B» y «C» no estarán disponibles".
     *
     * @param  list<string>  $names
     */
    private static function subject(array $names): string
    {
        $quoted = array_map(fn (string $name) => "«{$name}»", $names);
        $last = array_pop($quoted);
        $list = $quoted ? implode(', ', $quoted).' y '.$last : $last;

        return $list.(count($names) > 1 ? ' no estarán disponibles' : ' no estará disponible');
    }

    /**
     * Vuelve a estar disponible hoy a las 13:00.
     */
    public static function back(CarbonInterface $back): string
    {
        return 'Vuelve a estar disponible '.self::when(self::local($back)).'.';
    }

    /**
     * El texto de back() como HTML, para "Función no disponible".
     */
    public static function backHtml(CarbonInterface $back): string
    {
        return '<span '.self::dataAttributes('back', [], null, $back).'>'.e(self::back($back)).'</span>'.self::script();
    }

    /**
     * @param  list<string>  $names
     */
    private static function dataAttributes(string $type, array $names, ?CarbonInterface $off, ?CarbonInterface $back): string
    {
        return 'data-flags-text="'.$type.'" data-subject="'.e($names ? self::subject($names) : '').'"'
            .' data-off="'.e($off?->toIso8601String() ?? '').'" data-back="'.e($back?->toIso8601String() ?? '').'"';
    }

    /** "hoy a las 13:00", "mañana a la 1:00", "el mar 4 nov a las 9:00" */
    private static function when(CarbonInterface $time): string
    {
        return self::day($time).($time->hour === 1 ? ' a la ' : ' a las ').$time->format('G:i');
    }

    private static function day(CarbonInterface $time): string
    {
        $today = Carbon::now($time->getTimezone());

        return match (true) {
            $time->isSameDay($today) => 'hoy',
            $time->isSameDay($today->copy()->addDay()) => 'mañana',
            default => 'el '.str_replace('.', '', $time->copy()->locale('es')->translatedFormat('D j M')),
        };
    }

    private static function local(CarbonInterface $time): CarbonInterface
    {
        return $time->copy()->setTimezone((string) config('app.timezone', 'UTC'));
    }

    /**
     * Reescribe los textos con la hora del navegador y hace funcionar el botón de cerrar.
     * Las mismas frases que window() y back(), en JavaScript.
     */
    private static function script(): string
    {
        return <<<'HTML'
            <script>
            (function () {
              var day = new Intl.DateTimeFormat('es', { weekday: 'short', day: 'numeric', month: 'short' });
              var time = new Intl.DateTimeFormat('es', { hour: 'numeric', minute: '2-digit' });
              function same(a, b) { return a.toDateString() === b.toDateString(); }
              function dayText(d) {
                var today = new Date(), tomorrow = new Date(Date.now() + 864e5);
                return same(d, today) ? 'hoy' : same(d, tomorrow) ? 'mañana' : 'el ' + day.format(d).replace(/[.,]/g, '');
              }
              function when(d) { return dayText(d) + (d.getHours() === 1 ? ' a la ' : ' a las ') + time.format(d); }
              document.querySelectorAll('[data-flags-text]').forEach(function (el) {
                var off = el.dataset.off ? new Date(el.dataset.off) : null;
                var back = el.dataset.back ? new Date(el.dataset.back) : null;
                var subject = el.dataset.subject; // "«A» no estará disponible" (o "… no estarán disponibles")
                if (el.dataset.flagsText === 'back') {
                  el.textContent = 'Vuelve a estar disponible ' + when(back) + '.';
                } else if (!back) {
                  el.textContent = subject + ' a partir de ' + when(off) + '.';
                } else if (same(off, back)) {
                  el.textContent = subject + ' ' + dayText(off) + ' de ' + time.format(off) + ' a ' + time.format(back) + '.';
                } else {
                  el.textContent = subject + ' desde ' + when(off) + ' hasta ' + when(back) + '.';
                }
              });
              document.querySelectorAll('#flags-notices .flags-notice').forEach(function (notice) {
                var key = 'flags-notice:' + notice.dataset.flagsId;
                try { if (localStorage.getItem(key)) { notice.remove(); return; } } catch (e) {}
                notice.querySelector('[data-flags-close]').addEventListener('click', function () {
                  try { localStorage.setItem(key, '1'); } catch (e) {}
                  notice.remove();
                });
              });
            })();
            </script>
            HTML;
    }
}
