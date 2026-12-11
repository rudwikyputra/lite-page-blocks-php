<?php

declare(strict_types=1);

namespace LitePageBlocks;

/**
 * Server-side helper for Lite Page Blocks pages in PHP (Laravel or any framework).
 *
 * Port of `hydrateHtml` from @litepageblocks/core: fills data-bound lists and `{{ namespace.key }}` variables in
 * the HTML saved by the editor. Output is byte-for-byte the same as the JS version (see php/tests).
 *
 *   $html = LpbPage::hydrate($page->html, data: ['capaian' => ['ton' => Capaian::sum('ton')]]);
 *   echo LpbPage::document($page->toArray(), data: [...]);   // full HTML page
 */
final class LpbPage
{
    private const TEMPLATE_RE = '/<template data-lpb-item([^>]*)>([\s\S]*?)<\/template>/';
    private const VAR_RE = '/\{\{\s*(num:)?\s*([A-Za-z_][\w-]*(?:\.[\w-]+)+)\s*(?:\|\s*([^}]*?))?\s*\}\}/';

    /**
     * Fill bound lists and data variables.
     *
     * @param array<string, mixed> $data      values for `{{ namespace.key }}` variables
     * @param array<int, array<string, mixed>> $sources data sources (as stored from the editor)
     * @param null|callable(string $url, array $source): mixed $fetchJson returns decoded JSON;
     *        default uses file_get_contents. Add auth, caching (Cache::remember) here.
     * @param null|array<int, string> $allowedHosts hosts sources may call ('api.example.com', '*.example.org',
     *        'localhost'); all others are refused and listed ones may be private. '*' = any public host.
     *        Null or empty = only this website's host (APP_URL, else SERVER_NAME), see ownHosts().
     * @param bool $allowPrivate allow loopback/private addresses without listing them (local dev only).
     */
    /**
     * @param array<string, string> $slots Trusted host HTML for named slots (`<!--lpb-slot:NAME-->...<!--/lpb-slot:NAME-->`).
     */
    public static function hydrate(string $html, array $data = [], array $sources = [], ?callable $fetchJson = null, ?array $allowedHosts = null, bool $allowPrivate = false, array $slots = []): string
    {
        $inner = $fetchJson ?? [self::class, 'defaultFetch'];
        $hosts = $allowedHosts ?: self::ownHosts();
        $fetch = function (string $url, array $source) use ($inner, $hosts, $allowPrivate) {
            $reason = $hosts ? self::checkSourceUrl($url, $hosts, $allowPrivate) : 'no allowed hosts (set APP_URL or allowedHosts)';
            if ($reason !== null) {
                throw new \RuntimeException("lpb: source refused ($reason)");
            }
            return $inner($url, $source);
        };

        // 1. Bound lists.
        $html = preg_replace_callback(self::TEMPLATE_RE, function (array $m) use ($sources, $fetch): string {
            $attrs = $m[1];
            $template = $m[2];
            $source = self::findSource($sources, self::attr($attrs, 'data-lpb-source'));
            $binding = json_decode(self::attr($attrs, 'data-lpb-binding') ?: '{}', true);
            $binding = is_array($binding) ? $binding : [];
            $empty = isset($binding['empty']) && $binding['empty'] !== '' ? self::emptyMessage((string) $binding['empty']) : '';
            if ($source === null) {
                return $empty;
            }
            try {
                $limit = isset($binding['limit']) ? (int) $binding['limit'] : null;
                $json = $fetch(self::buildSourceUrl($source, $binding['params'] ?? [], $limit), $source);
                $items = self::toBlockItems(self::mapSourceItems($source, self::extractItems($json, (string) ($source['itemsPath'] ?? ''))), $binding['fields'] ?? [], $limit);
                $urls = array_values(array_filter(explode(',', self::attr($attrs, 'data-lpb-urls')), 'strlen'));
                return $items ? implode('', array_map(fn ($it) => self::fillTemplate($template, $it, $urls), $items)) : $empty;
            } catch (\Throwable) {
                return $empty;
            }
        }, $html) ?? $html;

        // 2. Variables; namespaces missing from $data but matching a source id are fetched from it.
        preg_match_all(self::VAR_RE, $html, $all);
        foreach (array_unique(array_map(fn ($p) => explode('.', $p)[0], $all[2] ?? [])) as $ns) {
            if (array_key_exists($ns, $data)) {
                continue;
            }
            $source = self::findSource($sources, $ns);
            if ($source === null) {
                continue;
            }
            try {
                $data[$ns] = self::getPath($fetch(self::buildSourceUrl($source), $source), (string) ($source['itemsPath'] ?? ''));
            } catch (\Throwable) {
                // fallbacks apply
            }
        }

        return self::applySlots(self::applyVariables($html, $data), $slots);
    }

    /**
     * A complete HTML document from the fields saved by the editor (`document`, `html`, `css`, `head`, `js`).
     *
     * @param array<string, mixed> $page
     * @param array<string, mixed> $data
     */
    public static function document(array $page, array $data = [], array $sources = [], ?callable $fetchJson = null, string $lang = 'id', ?array $allowedHosts = null, bool $allowPrivate = false, array $seo = [], array $slots = []): string
    {
        $doc = is_string($page['document'] ?? null) ? json_decode($page['document'], true) : ($page['document'] ?? []);
        $head = self::seoHead(is_array($doc) ? $doc : [], $seo + ['data' => $data]);
        $body = self::hydrate((string) ($page['html'] ?? ''), $data, $sources, $fetchJson, $allowedHosts, $allowPrivate, $slots);
        $css = str_ireplace('</style', '<\/style', (string) ($page['css'] ?? ''));
        $js = (string) ($page['js'] ?? '');

        return '<!doctype html><html lang="' . self::esc($lang) . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1">' . $head
            . ($page['head'] ?? '') . '<style>body{margin:0}' . "\n" . $css . '</style></head><body>' . $body
            . ($js !== '' ? '<script>' . $js . '</script>' : '') . '</body></html>';
    }

    // ─── SEO ───────────────────────────────────────────────────────────────────

    /**
     * Port of `resolveSeo`: the page's SEO values in a language, variables filled.
     *
     * @param array<string, mixed> $doc page document
     * @param array<string, mixed> $options locale, url, siteName, titleTemplate, defaultImage, alternates, type, data
     * @return array{title: string, description: string, image: string, canonical: string, noindex: bool}
     */
    public static function resolveSeo(array $doc, array $options = []): array
    {
        $meta = is_array($doc['meta'] ?? null) ? $doc['meta'] : [];
        $locale = $options['locale'] ?? null;
        $t = ($locale && is_array($meta['i18n'][$locale] ?? null)) ? $meta['i18n'][$locale] : [];
        $data = is_array($options['data'] ?? null) ? $options['data'] : [];
        $fill = static function ($s) use ($data): string {
            $s = (string) ($s ?? '');
            if ($s === '') return '';
            $out = self::applyVariables($s, $data);
            return html_entity_decode(str_replace(['&#123;', '&#125;'], ['{', '}'], $out), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        };
        $pick = static fn (...$v) => array_values(array_filter($v, static fn ($x) => is_string($x) && $x !== ''))[0] ?? '';
        $title = $fill($pick($t['title'] ?? null, $meta['seoTitle'] ?? null, $meta['title'] ?? null));
        $tpl = (string) ($options['titleTemplate'] ?? '');

        return [
            'title' => $tpl !== '' && $title !== '' ? str_replace('%s', $title, $tpl) : $title,
            'description' => $fill($pick($t['description'] ?? null, $meta['description'] ?? null)),
            'image' => $pick($fill($pick($t['image'] ?? null, $meta['image'] ?? null)), $options['defaultImage'] ?? null),
            'canonical' => $pick($meta['canonical'] ?? null, $options['url'] ?? null),
            'noindex' => !empty($meta['noindex']),
        ];
    }

    /**
     * Port of `seoHead`: title, description, robots, canonical, Open Graph, Twitter card, hreflang.
     *
     * @param array<string, mixed> $doc page document
     * @param array<string, mixed> $options see resolveSeo
     */
    public static function seoHead(array $doc, array $options = []): string
    {
        $s = self::resolveSeo($doc, $options);
        $out = ['<title>' . self::esc($s['title']) . '</title>'];
        $meta = static function (string $attr, string $key, string $value) use (&$out): void {
            if ($value !== '') $out[] = '<meta ' . $attr . '="' . $key . '" content="' . self::esc($value) . '">';
        };
        $meta('name', 'description', $s['description']);
        if ($s['noindex']) $out[] = '<meta name="robots" content="noindex,nofollow">';
        if ($s['canonical'] !== '') $out[] = '<link rel="canonical" href="' . self::safeUrl($s['canonical']) . '">';
        foreach ((array) ($options['alternates'] ?? []) as $lang => $href) {
            $out[] = '<link rel="alternate" hreflang="' . self::esc($lang) . '" href="' . self::safeUrl($href) . '">';
        }
        $meta('property', 'og:type', (string) ($options['type'] ?? 'website'));
        $meta('property', 'og:title', $s['title']);
        $meta('property', 'og:description', $s['description']);
        if ($s['canonical'] !== '') $out[] = '<meta property="og:url" content="' . self::safeUrl($s['canonical']) . '">';
        if ($s['image'] !== '') $out[] = '<meta property="og:image" content="' . self::safeUrl($s['image']) . '">';
        $meta('property', 'og:site_name', (string) ($options['siteName'] ?? ''));
        if (!empty($options['locale'])) $meta('property', 'og:locale', (string) $options['locale']);
        $meta('name', 'twitter:card', $s['image'] !== '' ? 'summary_large_image' : 'summary');

        return implode('', $out);
    }

    // ─── Shared parts (header / footer / sidebar) ──────────────────────────────

    /** Port of `LAYOUT_CSS` in @litepageblocks/core. */
    public const LAYOUT_CSS = ".lpb-layout__body{display:grid;grid-template-columns:minmax(0,1fr)}\n"
        . "@media (min-width:900px){.lpb-layout--sidebar-left .lpb-layout__body{grid-template-columns:var(--lpb-sidebar-width,280px) minmax(0,1fr)}.lpb-layout--sidebar-right .lpb-layout__body{grid-template-columns:minmax(0,1fr) var(--lpb-sidebar-width,280px)}.lpb-layout--sidebar-right .lpb-layout__sidebar{order:2}.lpb-layout__sidebar>.lpb-part{position:sticky;top:0;max-height:100vh;overflow:auto}}\n"
        . ".lpb-layout__main{min-width:0}\n"
        . ".lpb-layout--header-overlay{position:relative}\n"
        . '.lpb-layout.lpb-layout--header-overlay>.lpb-part--header{position:absolute;top:0;left:0;right:0;z-index:50;background:transparent}';

    /**
     * Port of `resolveLayout`: part ids a page uses (its own choice per area, else the site default).
     *
     * @param array<string, mixed>|string $document page document (array or JSON)
     * @param array<string, mixed> $site defaults: ['header' => id, 'footer' => id, 'sidebar' => id, 'sidebarSide' => 'left']
     * @return array{header: ?string, footer: ?string, sidebar: ?string, sidebarSide: string, headerOverlay: bool}
     */
    public static function resolveLayout(array|string $document, array $site = []): array
    {
        $doc = is_string($document) ? (json_decode($document, true) ?: []) : $document;
        $own = is_array($doc['layout'] ?? null) ? $doc['layout'] : [];
        $pick = function (string $area) use ($own, $site): ?string {
            $v = array_key_exists($area, $own) ? $own[$area] : ($site[$area] ?? null);
            return $v === null || $v === '' ? null : (string) $v;
        };
        return [
            'header' => $pick('header'),
            'footer' => $pick('footer'),
            'sidebar' => $pick('sidebar'),
            'sidebarSide' => ($own['sidebarSide'] ?? $site['sidebarSide'] ?? 'left') === 'right' ? 'right' : 'left',
            'headerOverlay' => (bool) ($own['headerOverlay'] ?? $site['headerOverlay'] ?? false),
        ];
    }

    /**
     * Port of `composeLayout`: one output (html, css, head, js) from a page and its parts, each stored
     * separately. Pass the result to `document()` (add 'document' => the page document for the title).
     *
     * @param array<string, mixed> $page stored output: html, css, head, js
     * @param array<string, mixed>|null $header
     * @param array<string, mixed>|null $footer
     * @param array<string, mixed>|null $sidebar
     * @return array{html: string, css: string, head: string, js: string}
     */
    public static function layout(array $page, ?array $header = null, ?array $footer = null, ?array $sidebar = null, string $sidebarSide = 'left', bool $headerOverlay = false): array
    {
        $side = $sidebarSide === 'right' ? 'right' : 'left';
        $parts = array_values(array_filter([$header, $page, $footer, $sidebar]));
        $main = '<main class="lpb-layout__main">' . ($page['html'] ?? '') . '</main>';
        $body = $sidebar
            ? '<div class="lpb-layout__body"><aside class="lpb-layout__sidebar">' . ($sidebar['html'] ?? '') . '</aside>' . $main . '</div>'
            : '<div class="lpb-layout__body">' . $main . '</div>';
        $heads = [];
        foreach ($parts as $p) {
            preg_match_all('/<[^>]+>/', (string) ($p['head'] ?? ''), $m);
            foreach ($m[0] as $tag) {
                $heads[$tag] = true;
            }
        }
        return [
            'html' => '<div class="lpb-layout' . ($sidebar ? ' lpb-layout--sidebar-' . $side : '') . ($header && $headerOverlay ? ' lpb-layout--header-overlay' : '') . '">' . ($header['html'] ?? '') . $body . ($footer['html'] ?? '') . '</div>',
            'css' => self::mergeChunks([...array_map(fn ($p) => (string) ($p['css'] ?? ''), $parts), "/*lpb:layout*/\n" . self::LAYOUT_CSS]),
            'head' => implode('', array_keys($heads)),
            'js' => self::mergeChunks(array_map(fn ($p) => (string) ($p['js'] ?? ''), $parts)),
        ];
    }

    /**
     * A part (header/footer/sidebar) on its own, for host pages not made with the builder (Blade
     * layouts): returns hydrated html plus css/head/js to put in your layout.
     *
     * @param array<string, mixed> $part stored output of the part: html, css, head, js
     * @param array<string, mixed> $data
     * @param array<int, array<string, mixed>> $sources
     * @param array<int, string> $allowedHosts
     * @return array{html: string, css: string, head: string, js: string}
     */
    public static function part(array $part, array $data = [], array $sources = [], ?callable $fetchJson = null, ?array $allowedHosts = null, bool $allowPrivate = false): array
    {
        return [
            'html' => self::hydrate((string) ($part['html'] ?? ''), $data, $sources, $fetchJson, $allowedHosts, $allowPrivate),
            'css' => str_ireplace('</style', '<\/style', (string) ($part['css'] ?? '')),
            'head' => (string) ($part['head'] ?? ''),
            'js' => (string) ($part['js'] ?? ''),
        ];
    }

    /** Port of `mergeChunks`: shared chunks once, site then custom code last. */
    public static function mergeChunks(array $outputs): string
    {
        $seen = [];
        $out = [];
        $site = [];
        $custom = [];
        foreach ($outputs as $text) {
            foreach (preg_split('/(?=\/\*lpb:[^*\n]+\*\/\n)/', (string) $text) ?: [] as $piece) {
                if (trim($piece) === '') {
                    continue;
                }
                $key = preg_match('/^\/\*lpb:([^*\n]+)\*\/\n/', $piece, $m) ? $m[1] : null;
                if ($key !== null && preg_match('/^(base|block:.+|site|reveal|active|layout)$/', $key)) {
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                }
                $clean = preg_replace('/\n\z/', '', $piece);
                if ($key === 'site') {
                    $site[] = $clean;
                } elseif ($key === 'custom') {
                    $custom[] = $clean;
                } else {
                    $out[] = $clean;
                }
            }
        }
        return implode("\n", [...$out, ...$site, ...$custom]);
    }

    /** Replace `{{ ns.path }}`, `{{ ns.path | fallback }}` and `{{num: ns.path | 0}}`. */
    public static function applyVariables(string $html, array $data): string
    {
        return preg_replace_callback(self::VAR_RE, function (array $m) use ($data): string {
            $num = ($m[1] ?? '') !== '';
            $value = self::getPath($data, $m[2]);
            $fb = $m[3] ?? null;
            if ($num) {
                $n = is_int($value) || is_float($value) ? (float) $value : self::parseNumber((string) (is_scalar($value) ? $value : ''));
                if ($n !== null && is_finite($n)) {
                    return self::num($n);
                }
                $f = trim(self::unescape((string) $fb));
                return is_numeric($f) ? self::num((float) $f) : '0';
            }
            if ($value === null || is_array($value) || is_object($value)) {
                return $fb ?? '';
            }
            return preg_match('/^\s*(javascript|vbscript|data):/i', self::str($value)) ? '#' : self::escData($value);
        }, $html) ?? $html;
    }

    /**
     * Replace `<!--lpb-slot:NAME-->...<!--/lpb-slot:NAME-->` markers with trusted host HTML.
     * Missing slots keep their fallback/sample content (unwrapped).
     *
     * @param array<string, string> $slots
     */
    public static function applySlots(string $html, array $slots = []): string
    {
        return preg_replace_callback(
            '/<!--lpb-slot:([a-z0-9-]+)-->(.*?)<!--\/lpb-slot:\1-->/s',
            static fn (array $m): string => array_key_exists($m[1], $slots) ? (string) $slots[$m[1]] : $m[2],
            $html,
        ) ?? $html;
    }

    // ─── Port of @litepageblocks/core data helpers ───────────────────────────────────────

    public static function esc(mixed $value): string
    {
        return strtr(self::str($value), ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;', "'" => '&#39;']);
    }

    public static function escData(mixed $value): string
    {
        return strtr(self::esc($value), ['{' => '&#123;', '}' => '&#125;']);
    }

    public static function safeUrl(mixed $value): string
    {
        $url = trim(self::str($value));
        $compact = strtolower(preg_replace('/\s/', '', $url) ?? '');
        if (preg_match('/^(javascript|vbscript):/', $compact)) {
            return '#';
        }
        if (str_starts_with($compact, 'data:') && !preg_match('/^data:image\/(png|jpe?g|gif|webp|avif);/', $compact)) {
            return '#';
        }
        return self::esc($url);
    }

    public static function getPath(mixed $obj, string $path): mixed
    {
        if ($path === '') {
            return $obj;
        }
        foreach (explode('.', $path) as $key) {
            if (is_array($obj) && array_key_exists($key, $obj)) {
                $obj = $obj[$key];
            } elseif (is_object($obj) && isset($obj->{$key})) {
                $obj = $obj->{$key};
            } else {
                return null;
            }
        }
        return $obj;
    }

    /** @return array<int, mixed> */
    public static function extractItems(mixed $json, string $itemsPath = ''): array
    {
        $at = self::getPath($json, $itemsPath);
        if (is_array($at) && array_is_list($at)) {
            return $at;
        }
        if ($itemsPath === '' && is_array($json)) {
            foreach ($json as $v) {
                if (is_array($v) && array_is_list($v)) {
                    return $v;
                }
            }
        }
        return [];
    }

    public static function readField(mixed $raw, string $spec): mixed
    {
        if (str_contains($spec, '{')) {
            return preg_replace_callback('/\{([^}]+)\}/', fn ($m) => self::str(self::getPath($raw, trim($m[1]))), $spec);
        }
        $v = self::getPath($raw, $spec);
        if ($v === null) {
            return '';
        }
        return is_array($v) || is_object($v) ? json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $v;
    }

    /** @return array<int, array<string, mixed>> */
    public static function mapSourceItems(array $source, array $raw): array
    {
        return array_map(function ($r) use ($source) {
            $out = [];
            foreach (($source['fields'] ?? []) as $name => $spec) {
                $out[$name] = self::readField($r, (string) $spec);
            }
            return $out;
        }, $raw);
    }

    /** @return array<int, array<string, mixed>> */
    public static function toBlockItems(array $items, array $fieldMap, ?int $limit = null): array
    {
        $list = $limit ? array_slice($items, 0, $limit) : $items;
        return array_map(function ($it) use ($fieldMap) {
            $out = [];
            foreach ($fieldMap as $blockField => $sourceField) {
                $out[$blockField] = $it[$sourceField] ?? '';
            }
            return $out;
        }, $list);
    }

    public static function fillTemplate(string $template, array $item, array $urlFields = []): string
    {
        return preg_replace_callback('/\{\{\s*([\w-]+)\s*\}\}/', function ($m) use ($item, $urlFields) {
            $v = $item[$m[1]] ?? null;
            return in_array($m[1], $urlFields, true) ? strtr(self::safeUrl($v), ['{' => '&#123;', '}' => '&#125;']) : self::escData($v);
        }, $template) ?? $template;
    }

    public static function buildSourceUrl(array $source, array $values = [], ?int $limit = null): string
    {
        $url = (string) ($source['url'] ?? '');
        $parts = parse_url($url) ?: [];
        $query = [];
        if (isset($parts['query'])) {
            foreach (explode('&', $parts['query']) as $pair) {
                if ($pair === '') {
                    continue;
                }
                [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
                $query[urldecode($k)] = urldecode($v);
            }
        }
        foreach (($source['params'] ?? []) as $name => $def) {
            $v = $values[$name] ?? ($def['default'] ?? null);
            if ($v !== null && $v !== '') {
                $query[(string) $def['query']] = self::str($v);
            }
        }
        if ($limit && !empty($source['limitParam'])) {
            $query[(string) $source['limitParam']] = (string) $limit;
        }
        $qs = implode('&', array_map(fn ($k, $v) => urlencode((string) $k) . '=' . urlencode((string) $v), array_keys($query), $query));
        $base = isset($parts['scheme']) ? $parts['scheme'] . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '') : '';
        $path = $parts['path'] ?? '/';
        return $base . ($path === '' ? '/' : $path) . ($qs !== '' ? '?' . $qs : '');
    }

    /**
     * Port of `checkSourceUrl`: null when the URL may be fetched, otherwise the reason. Only http(s);
     * private, loopback and link-local addresses are refused unless listed or $allowPrivate. Also
     * checks what the host name resolves to.
     *
     * @param array<int, string> $allowedHosts
     */
    public static function checkSourceUrl(string $url, array $allowedHosts = [], bool $allowPrivate = false): ?string
    {
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'])) {
            return 'invalid url';
        }
        if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return 'scheme not allowed';
        }
        if (!isset($parts['host']) || $parts['host'] === '') {
            return 'invalid url';
        }
        $host = rtrim(strtolower(trim($parts['host'], '[]')), '.');
        if ($allowedHosts) {
            foreach ($allowedHosts as $p) {
                $p = strtolower(trim((string) $p));
                if ($host === $p || (str_starts_with($p, '*.') && str_ends_with($host, substr($p, 1)) && strlen($host) > strlen($p) - 1)) {
                    return null;
                }
            }
            // Without '*' a list is exclusive; with '*' any public host passes the checks below.
            if (!in_array('*', $allowedHosts, true)) {
                return 'host not allowed';
            }
        }
        if ($allowPrivate) {
            return null;
        }
        if ($host === 'localhost' || preg_match('/\.(localhost|local|internal|localdomain)$/', $host)) {
            return 'private address';
        }
        $literal = filter_var($host, FILTER_VALIDATE_IP) !== false;
        $ips = $literal ? [$host] : (gethostbynamel($host) ?: []);
        if (!$literal && function_exists('dns_get_record')) {
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $r) {
                $ips[] = (string) ($r['ipv6'] ?? '');
            }
        }
        foreach ($ips as $ip) {
            if (self::isPrivateIp($ip)) {
                return 'private address';
            }
        }
        return null;
    }

    public static function isPrivateIp(string $ip): bool
    {
        if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $ip, $m)) {
            $ip = $m[1];
        }
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return true;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            [$a, $b] = array_map('intval', explode('.', $ip));
            return $a === 0 || $a === 10 || $a === 127 || ($a === 169 && $b === 254) || ($a === 172 && $b >= 16 && $b <= 31)
                || ($a === 192 && $b === 168) || ($a === 100 && $b >= 64 && $b <= 127) || $a >= 224;
        }
        $ip = strtolower($ip);
        return $ip === '::1' || $ip === '::' || preg_match('/^(f[cd]|fe[89ab])/', $ip) === 1;
    }

    // ─── internals ────────────────────────────────────────────────────────────

    public static function defaultFetch(string $url, array $source): mixed
    {
        return (self::fetcher())($url, $source);
    }

    // ─── Auth, proxy, caching ──────────────────────────────────────────────────

    /**
     * This website's host, the default for `allowedHosts`: host of the APP_URL environment variable,
     * else SERVER_NAME. Empty in a CLI without APP_URL (then nothing is fetched).
     *
     * @return array<int, string>
     */
    public static function ownHosts(): array
    {
        $appUrl = getenv('APP_URL') ?: ($_ENV['APP_URL'] ?? $_SERVER['APP_URL'] ?? '');
        $host = $appUrl ? parse_url((string) $appUrl, PHP_URL_HOST) : ($_SERVER['SERVER_NAME'] ?? null);
        return is_string($host) && $host !== '' ? [strtolower($host)] : [];
    }

    /**
     * A `$fetchJson` that adds credentials by the source's `auth` name. No redirects, size cap, timeout.
     *
     *   LpbPage::fetcher(auth: [
     *       'sipsn' => fn () => ['Authorization' => 'Bearer ' . env('SIPSN_TOKEN')],
     *       'user'  => ['headers' => fn () => ['Authorization' => 'Bearer ' . session('api_token')], 'hosts' => ['api.example.com']],
     *   ], onUnauthorized: fn (string $name) => $name === 'user' && refreshApiToken())
     *
     * A credential is a callable returning headers, or ['headers' => callable, 'hosts' => [...]] to send it
     * only to those hosts. A source naming an unknown credential fails (its block shows the empty text).
     * On 401/403, `onUnauthorized($name)` may refresh the token; returning true retries once.
     *
     * @param array<string, callable|array{headers: callable, hosts?: array<int, string>}> $auth
     * @return \Closure(string, array): mixed
     */
    public static function fetcher(array $auth = [], ?callable $onUnauthorized = null, int $timeout = 8, int $maxBytes = 5242880): \Closure
    {
        return static function (string $url, array $source) use ($auth, $onUnauthorized, $timeout, $maxBytes): mixed {
            $name = isset($source['auth']) && $source['auth'] !== '' ? (string) $source['auth'] : null;
            $cred = null;
            if ($name !== null) {
                $cred = $auth[$name] ?? throw new \RuntimeException("lpb: credential \"$name\" is not configured");
                $hosts = is_array($cred) ? ($cred['hosts'] ?? []) : [];
                if ($hosts && self::checkSourceUrl($url, $hosts, true) !== null) {
                    throw new \RuntimeException("lpb: credential \"$name\" may not be sent to this host");
                }
            }
            $headers = static fn (): array => $cred === null ? [] : (array) (is_array($cred) ? $cred['headers'] : $cred)();
            [$status, $body] = self::request($url, $headers(), $timeout, $maxBytes);
            if (($status === 401 || $status === 403) && $name !== null && $onUnauthorized !== null && $onUnauthorized($name) === true) {
                [$status, $body] = self::request($url, $headers(), $timeout, $maxBytes);
            }
            if ($status < 200 || $status >= 300) {
                throw new \RuntimeException("lpb: HTTP $status from $url");
            }
            return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        };
    }

    /** @return array{0: int, 1: string} status and body */
    private static function request(string $url, array $headers, int $timeout, int $maxBytes): array
    {
        $lines = "Accept: application/json\r\n";
        foreach ($headers as $k => $v) {
            if (preg_match('/[\r\n]/', $k . $v)) {
                throw new \RuntimeException('lpb: invalid header');
            }
            $lines .= "$k: $v\r\n";
        }
        // No redirects (they could lead to a private address after the check, or leak the token).
        $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'follow_location' => 0, 'max_redirects' => 0, 'ignore_errors' => true, 'header' => $lines]]);
        $body = @file_get_contents($url, false, $ctx, 0, $maxBytes);
        $response = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
        if ($body === false || !$response) {
            throw new \RuntimeException("lpb: fetch failed for $url");
        }
        preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $response[0], $m);
        return [(int) ($m[1] ?? 0), $body];
    }

    /**
     * Editor proxy: the editor (option `proxyUrl`) calls `GET proxyUrl?url=…&source=…&auth=…`; answer with
     * `response()->json(LpbPage::proxy($request->query(), $fetch))`. Put the route behind admin auth.
     * The URL goes through the same host check as page renders, and the credential's own `hosts`.
     *
     * @param array<string, mixed> $query url, source (id), auth (credential name, optional)
     */
    public static function proxy(array $query, ?callable $fetch = null, ?array $allowedHosts = null, bool $allowPrivate = false): mixed
    {
        $url = (string) ($query['url'] ?? '');
        $hosts = $allowedHosts ?: self::ownHosts();
        $reason = $hosts ? self::checkSourceUrl($url, $hosts, $allowPrivate) : 'no allowed hosts';
        if ($reason !== null) {
            throw new \InvalidArgumentException("lpb: source refused ($reason)");
        }
        $source = ['id' => (string) ($query['source'] ?? ''), 'url' => $url];
        if (!empty($query['auth'])) {
            $source['auth'] = (string) $query['auth'];
        }
        return ($fetch ?? [self::class, 'defaultFetch'])($url, $source);
    }

    /**
     * Port of `sourcesUsed`: ids of the sources a stored page HTML fetches from.
     *
     * @return array<int, string>
     */
    public static function sourcesUsed(string $html, array $sources): array
    {
        $ids = [];
        preg_match_all(self::TEMPLATE_RE, $html, $tpl, PREG_SET_ORDER);
        foreach ($tpl as $m) {
            $ids[self::attr($m[1], 'data-lpb-source')] = true;
        }
        preg_match_all(self::VAR_RE, $html, $vars);
        foreach ($vars[2] ?? [] as $p) {
            $ids[explode('.', $p)[0]] = true;
        }
        $out = [];
        foreach ($sources as $s) {
            if (isset($ids[$s['id'] ?? ''])) {
                $out[] = (string) $s['id'];
            }
        }
        return $out;
    }

    /**
     * Port of `isPersonal`: the page shows per-user data (a source whose `auth` is one of `$perUser`).
     * Serve it with `Cache-Control: private, no-store`.
     *
     * @param array<int, string> $perUser credential names holding the logged-in user's token
     */
    public static function isPersonal(string $html, array $sources, array $perUser): bool
    {
        $used = array_flip(self::sourcesUsed($html, $sources));
        foreach ($sources as $s) {
            if (isset($used[$s['id'] ?? '']) && !empty($s['auth']) && in_array($s['auth'], $perUser, true)) {
                return true;
            }
        }
        return false;
    }

    /** Port of `emptyMessage`. */
    public static function emptyMessage(string $text): string
    {
        return '<p class="lpb-empty">' . self::escData($text) . '</p>';
    }

    private static function findSource(array $sources, string $id): ?array
    {
        foreach ($sources as $s) {
            if (($s['id'] ?? null) === $id) {
                return $s;
            }
        }
        return null;
    }

    private static function attr(string $attrs, string $name): string
    {
        return preg_match('/' . preg_quote($name, '/') . '="([^"]*)"/', $attrs, $m) ? self::unescape($m[1]) : '';
    }

    private static function unescape(string $s): string
    {
        return strtr($s, ['&quot;' => '"', '&#39;' => "'", '&lt;' => '<', '&gt;' => '>', '&amp;' => '&']);
    }

    /** Same string form as JS `String(value)`. */
    private static function str(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value) => (string) $value,
            is_float($value) => self::num($value),
            is_array($value), is_object($value) => '',
            default => (string) $value,
        };
    }

    /** JS-compatible number formatting (497, 9.94, -0.5). */
    private static function num(float $n): string
    {
        if (floor($n) === $n && abs($n) < 1e15) {
            return (string) (int) $n;
        }
        // Shortest round-trip form, like JS (needs the default serialize_precision = -1).
        return (string) json_encode($n);
    }

    /** JS parseFloat on an Indonesian-formatted number: "1.250" → 1250, "9,94" → 9.94. */
    private static function parseNumber(string $s): ?float
    {
        $s = preg_replace('/\s/', '', $s) ?? '';
        $s = preg_replace('/\.(?=\d{3}\b)/', '', $s) ?? '';
        $s = preg_replace('/,/', '.', $s, 1) ?? '';
        return preg_match('/^[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?/', $s, $m) ? (float) $m[0] : null;
    }
}
