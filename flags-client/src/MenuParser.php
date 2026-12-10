<?php

namespace FlagsPortal\Client;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;

/**
 * Lee el menú de un sistema en sus plantillas (Blade, o PHP con HTML) sin ejecutarlas:
 * cada enlace del menú con los títulos de los grupos que lo contienen.
 *
 *   <li class="nav-header">VENTAS</li>                       [
 *   <li><a href="#">Facturación</a>                             ['labels' => ['Ventas', 'Facturación › Facturas'],
 *     <ul><li><a href="{{ route('facturas.index') }}">           'href' => "{{ route('facturas.index') }}"],
 *       Facturas</a></li></ul></li>                           ]
 *
 * Entiende las formas habituales: listas anidadas (AdminLTE, treeview), desplegables
 * (dropdown-menu), bloques plegables (collapse, x-collapse de Alpine), títulos de sección
 * (nav-header, dropdown-header, h6) y los componentes de Blade de Breeze o Jetstream
 * (<x-nav-link :href="...">, <x-dropdown> con <x-slot name="trigger"> y "content"). Como mucho dos niveles: el grupo de fuera y el enlace (los
 * grupos intermedios van en el nombre del enlace).
 *
 * IMPORTANTE: standalone/flags.php lleva una copia de esta clase (PHP sin framework no
 * tiene autoload). Si se cambia aquí, hay que cambiarla allí igual.
 */
final class MenuParser
{
    /** Pistas de que un elemento (o el archivo) es un menú. */
    private const MENU_HINT = '/menu|sidebar|side-?nav|navbar|nav-?bar|navigation|navegacion|treeview|dropdown|barra|lateral/i';

    /** Pistas de que un elemento contiene un submenú. */
    private const CONTAINER_HINT = '/(^|\s)(collapse|dropdown-menu|submenu|sub-menu|nav-treeview|treeview-menu|menu-sub|nav-second-level|nav-third-level|children|hijos|submenu-\w+)(\s|$)/i';

    /** El logo o nombre del sistema arriba del menú: no es una opción del menú. */
    private const BRAND_HINT = '/brand|logo/i';

    /** Lo que no es parte del nombre: contadores, iconos, flechas, textos para lectores de pantalla. */
    private const SKIP_HINT = '/badge|sr-only|visually-hidden|caret|arrow|tooltip|count|contador/i';

    /**
     * Enlaces del menú de una plantilla, en el orden del archivo.
     *
     * @param  bool  $wholeFile  el archivo entero es un menú (se llama menu.php, sidebar.blade.php...)
     * @return list<array{labels: list<string>, href: string}>
     */
    public static function parse(string $source, bool $wholeFile = false): array
    {
        if (stripos($source, '<a') === false || ! class_exists(DOMDocument::class)) {
            return [];
        }

        $codes = [];
        $html = self::protectCode($source, $codes);

        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<meta http-equiv="Content-Type" content="text/html; charset=utf-8"><div id="__flags_root">'.$html.'</div>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $links = [];
        foreach ((new DOMXPath($dom))->query('//a[@href]') ?: [] as $a) {
            if (! $a instanceof DOMElement) {
                continue;
            }
            $href = trim(self::restore($a->getAttribute('href'), $codes, true));
            if (! self::isLink($href) || (! $wholeFile && ! self::insideMenu($a)) || self::isBrand($a)) {
                continue;
            }
            $label = self::label($a, $codes);
            if ($label === '') {
                continue;
            }
            $links[] = ['labels' => [...self::groups($a, $codes), $label], 'href' => $href];
        }

        return self::tidy($links);
    }

    /**
     * El código (PHP, Blade) se cambia por marcas __FX0__ que se recuperan después: así el
     * HTML se puede leer sin ejecutar nada. Del PHP se conserva el HTML de sus cadenas
     * (echo '<li><a href="ventas.php">Ventas</a></li>') y las directivas de Blade
     * (@if, @can, @flag...) se quitan.
     *
     * @param  list<string>  $codes
     */
    private static function protectCode(string $source, array &$codes): string
    {
        $mark = function (string $code) use (&$codes): string {
            $codes[] = $code;

            return '__FX'.(count($codes) - 1).'__';
        };

        $source = preg_replace('/\{\{--.*?--\}\}/s', '', $source) ?? $source;
        $source = self::bladeComponents($source);

        // PHP: el HTML de sus cadenas, o una marca.
        $source = preg_replace_callback('/<\?(?:php\b|=)?(.*?)(?:\?>|\z)/s', function (array $m) use ($mark) {
            $html = '';
            if (preg_match_all('/\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)"/s', $m[1], $strings, PREG_SET_ORDER)) {
                foreach ($strings as $string) {
                    $text = stripslashes($string[2] ?? '') ?: stripslashes($string[1]);
                    if (strpbrk($text, '<>') !== false) {
                        $html .= $text;
                    }
                }
            }

            return $html !== '' ? $html : $mark($m[0]);
        }, $source) ?? $source;

        $source = preg_replace_callback('/\{!!.*?!!\}|\{\{.*?\}\}/s', fn (array $m) => $mark($m[0]), $source) ?? $source;

        // Directivas de Blade, con sus paréntesis: @if(...), @class([...]), @endif...
        return preg_replace('/(?<![\w@.])@[a-zA-Z]+(\s*\((?:[^()]++|(?1))*\))?/', '', $source) ?? $source;
    }

    /**
     * Componentes de Blade convertidos en el HTML que entienden las demás reglas:
     *   <x-nav-link :href="route('x')">Ventas</x-nav-link>   ->  <a href="{{ route('x') }}">Ventas</a>
     *   <x-slot name="trigger">Ventas</x-slot>               ->  <span>Ventas</span>   (título del desplegable)
     *   <x-slot name="content">...enlaces...</x-slot>        ->  <div class="dropdown-menu">...</div>
     * También la forma corta <x-slot:trigger>.
     */
    private static function bladeComponents(string $source): string
    {
        if (stripos($source, '<x-') === false) {
            return $source;
        }

        // Atributos con comillas: dentro puede haber "->" (request()->routeIs(...)).
        $attributes = '((?:\s+[^\s=>\/]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))?)*)';

        // :href="route('x')" -> href="{{ route('x') }}"
        $source = preg_replace_callback('/<x-[\w.:-]+'.$attributes.'\s*\/?>/s', fn (array $m) => preg_replace(
            '/(\s):href\s*=\s*("([^"]*)"|\'([^\']*)\')/',
            '$1href="{{ $3$4 }}"',
            $m[0],
        ) ?? $m[0], $source) ?? $source;

        // Componentes con href: son enlaces.
        $links = [];
        $source = preg_replace_callback('/<x-([\w.:-]+)'.$attributes.'\s*>/s', function (array $m) use (&$links) {
            if (str_starts_with($m[1], 'slot') || ! preg_match('/\shref\s*=/', $m[2])) {
                return $m[0];
            }
            $links[$m[1]] = true;

            return '<a'.$m[2].'>';
        }, $source) ?? $source;
        foreach (array_keys($links) as $name) {
            $source = (string) preg_replace('/<\/x-'.preg_quote($name, '/').'\s*>/', '</a>', $source);
        }

        // Ranuras: la de los enlaces es el submenú; las demás (trigger, icon...), texto.
        $stack = [];

        return preg_replace_callback('/<x-slot(?::([\w-]+))?'.$attributes.'\s*>|<\/x-slot(?::[\w-]+)?\s*>/', function (array $m) use (&$stack) {
            if (str_starts_with($m[0], '</')) {
                return '</'.(array_pop($stack) ?? 'span').'>';
            }
            $name = $m[1] ?? '';
            if ($name === '' && preg_match('/\bname\s*=\s*["\']?([\w-]+)/', $m[2] ?? '', $found)) {
                $name = $found[1];
            }
            if (preg_match('/content|menu|items|links|list|body/i', $name)) {
                $stack[] = 'div';

                return '<div class="dropdown-menu">';
            }
            $stack[] = 'span';

            return '<span>';
        }, $source) ?? $source;
    }

    /**
     * Devuelve el código a su sitio. En los nombres ($asCode = false) solo queda el texto
     * de las traducciones: {{ __('Ventas') }} -> "Ventas"; el resto del código se quita.
     *
     * @param  list<string>  $codes
     */
    private static function restore(string $text, array $codes, bool $asCode = false): string
    {
        return preg_replace_callback('/__FX(\d+)__/', function (array $m) use ($codes, $asCode) {
            $code = $codes[(int) $m[1]] ?? '';
            if ($asCode) {
                return $code;
            }
            if (preg_match('/(?:\b__|\btrans|\blang|\b_e|\bgettext|\b_)\(\s*[\'"]([^\'"]+)[\'"]/', $code, $t)) {
                // 'menu.ventas' -> "ventas"
                return str_contains($t[1], ' ') ? $t[1] : ucfirst(str_replace(['_', '-'], ' ', (string) substr((string) strrchr('.'.$t[1], '.'), 1)));
            }

            return ' ';
        }, $text) ?? $text;
    }

    private static function isLink(string $href): bool
    {
        return $href !== '' && ! preg_match('/^(#|javascript:|mailto:|tel:|data:)/i', $href);
    }

    /** ¿Está en un menú? Un <nav>, <aside>, role="navigation" o algo con class/id de menú. */
    private static function insideMenu(DOMElement $element): bool
    {
        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
            if (in_array(strtolower($node->tagName), ['nav', 'aside'], true) || $node->getAttribute('role') === 'navigation'
                || preg_match(self::MENU_HINT, $node->getAttribute('class').' '.$node->getAttribute('id'))) {
                return true;
            }
        }

        return false;
    }

    /** Nombre del enlace: su texto sin iconos ni contadores, o su title. */
    private static function label(DOMElement $a, array $codes): string
    {
        $text = self::clean(self::restore(self::text($a), $codes));

        return $text !== '' ? $text : self::clean($a->getAttribute('title') ?: $a->getAttribute('aria-label'));
    }

    /**
     * Títulos de los grupos que contienen el enlace, de fuera hacia dentro: el título de
     * cada submenú (lo que va justo antes de la lista: <a href="#">Ventas</a><ul>...) y los
     * títulos de sección que van antes (<li class="nav-header">VENTAS</li>).
     *
     * @return list<string>
     */
    private static function groups(DOMElement $a, array $codes): array
    {
        $groups = [];
        for ($node = $a; $node instanceof DOMElement && $node->getAttribute('id') !== '__flags_root'; $node = $node->parentNode) {
            $tag = strtolower($node->tagName);
            if ($tag === 'a' || $tag === 'li') {
                $header = self::header($node, $codes);
                if ($header !== '') {
                    array_unshift($groups, $header);
                }
            }
            if ($node !== $a && self::isContainer($node)) {
                $title = self::containerTitle($node, $codes);
                if ($title !== '') {
                    array_unshift($groups, $title);
                }
            }
        }

        return $groups;
    }

    /** Título de sección antes del elemento, entre sus hermanos: el primero sin enlaces y con texto. */
    private static function header(DOMElement $element, array $codes): string
    {
        for ($node = $element->previousSibling; $node !== null; $node = $node->previousSibling) {
            if (! $node instanceof DOMElement) {
                continue;
            }
            if (self::hasLink($node, $codes) || self::isContainer($node)) {
                continue;
            }
            $tag = strtolower($node->tagName);
            $isTitle = in_array($tag, ['li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'dt', 'strong', 'b'], true)
                || preg_match('/header|title|heading|titulo|seccion|section|label|divider-text/i', $node->getAttribute('class'));
            if ($isTitle) {
                $text = self::clean(self::restore(self::text($node), $codes));
                if ($text !== '') {
                    return $text;
                }
            }
        }

        return '';
    }

    /** Título de un submenú: lo que va justo antes de él (el botón que lo abre), sin enlace real. */
    private static function containerTitle(DOMElement $container, array $codes): string
    {
        for ($node = $container->previousSibling; $node !== null; $node = $node->previousSibling) {
            if ($node instanceof DOMText && trim($node->nodeValue ?? '') === '') {
                continue;
            }
            if (! $node instanceof DOMElement || self::hasLink($node, $codes)) {
                return '';
            }

            return self::clean(self::restore(self::text($node), $codes));
        }

        return '';
    }

    private static function isContainer(DOMElement $element): bool
    {
        $tag = strtolower($element->tagName);

        return in_array($tag, ['ul', 'ol', 'menu'], true)
            || (in_array($tag, ['div', 'section', 'nav'], true) && preg_match(self::CONTAINER_HINT, $element->getAttribute('class')))
            || ($tag === 'div' && self::isAlpineSubmenu($element));
    }

    /**
     * Submenú plegable de Alpine: <button>Ventas</button><div x-show="abierto" x-collapse>...
     * (x-collapse, o x-show justo después del botón que lo abre).
     */
    private static function isAlpineSubmenu(DOMElement $element): bool
    {
        if ($element->hasAttribute('x-collapse')) {
            return true;
        }
        if (! $element->hasAttribute('x-show')) {
            return false;
        }
        for ($node = $element->previousSibling; $node !== null; $node = $node->previousSibling) {
            if ($node instanceof DOMElement) {
                return strtolower($node->tagName) === 'button';
            }
        }

        return false;
    }

    private static function isBrand(DOMElement $a): bool
    {
        $parent = $a->parentNode;

        return (bool) preg_match(self::BRAND_HINT, $a->getAttribute('class').' '.$a->getAttribute('id')
            .($parent instanceof DOMElement ? ' '.$parent->getAttribute('class') : ''));
    }

    /** ¿Tiene (o es) un enlace a otra página? Los href="#" que abren submenús no cuentan. */
    private static function hasLink(DOMElement $element, array $codes): bool
    {
        $anchors = strtolower($element->tagName) === 'a' ? [$element] : iterator_to_array($element->getElementsByTagName('a'));
        foreach ($anchors as $anchor) {
            if ($anchor instanceof DOMElement && self::isLink(trim(self::restore($anchor->getAttribute('href'), $codes, true)))) {
                return true;
            }
        }

        return false;
    }

    /** Texto visible, sin iconos, contadores ni submenús. */
    private static function text(DOMNode $node): string
    {
        if ($node instanceof DOMText) {
            return $node->nodeValue ?? '';
        }
        if (! $node instanceof DOMElement) {
            return '';
        }
        $tag = strtolower($node->tagName);
        if (in_array($tag, ['i', 'svg', 'img', 'script', 'style', 'ul', 'ol', 'select', 'input'], true)
            || preg_match(self::SKIP_HINT, $node->getAttribute('class')) || self::isContainer($node)) {
            return '';
        }
        $text = '';
        foreach ($node->childNodes as $child) {
            $text .= ' '.self::text($child);
        }

        return $text;
    }

    /** "  VENTAS : " -> "Ventas" */
    private static function clean(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES, 'UTF-8')), " \t\n\r\0\x0B:»«•·>-|");
        if ($text === '' || ! preg_match('/\pL/u', $text) || mb_strlen($text) > 60) {
            return '';
        }
        // Todo en mayúsculas (títulos de sección): "VENTAS" -> "Ventas".
        if (mb_strlen($text) > 3 && $text === mb_strtoupper($text)) {
            $text = mb_strtoupper(mb_substr($text, 0, 1)).mb_strtolower(mb_substr($text, 1));
        }

        return $text;
    }

    /**
     * Sin repetidos seguidos ("Ventas › Ventas"), sin el título que llevan TODOS los enlaces
     * (el nombre del sistema encima del menú) y como mucho dos niveles.
     *
     * @param  list<array{labels: list<string>, href: string}>  $links
     * @return list<array{labels: list<string>, href: string}>
     */
    private static function tidy(array $links): array
    {
        foreach ($links as $i => $link) {
            $labels = [];
            foreach ($link['labels'] as $label) {
                if ($labels === [] || mb_strtolower(end($labels)) !== mb_strtolower($label)) {
                    $labels[] = $label;
                }
            }
            $links[$i]['labels'] = $labels;
        }

        $first = $links[0]['labels'][0] ?? null;
        if ($first !== null && count($links) >= 3
            && array_filter($links, fn (array $link) => count($link['labels']) < 2 || $link['labels'][0] !== $first) === []) {
            foreach ($links as $i => $link) {
                array_shift($links[$i]['labels']);
            }
        }

        foreach ($links as $i => $link) {
            if (count($link['labels']) > 2) {
                $links[$i]['labels'] = [$link['labels'][0], implode(' › ', array_slice($link['labels'], 1))];
            }
        }

        return $links;
    }
}
