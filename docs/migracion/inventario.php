<?php
/** PHP CLI, mbstring. No arranca WordPress, ni carga credenciales ni conecta a MySQL. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit;
}
if (!extension_loaded('mbstring')) {
    throw new RuntimeException('Activa mbstring para validar los descriptores.');
}
$root = dirname(__DIR__, 2);
chdir($root);
define('ABSPATH', $root . '/');
$chat = $root . '/plugins/bsc-chat';
spl_autoload_register(static function (string $name) use ($chat): void {
    if (str_starts_with($name, 'BSC\\Chat\\')) {
        $file = $chat . '/src/' . str_replace('\\', '/', substr($name, 9)) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
});

function saveIndex(string $name, string $body): void {
    global $argv;
    $path = __DIR__ . '/origen/' . $name . '.md';
    $body = str_replace("\r\n", "\n", rtrim($body)) . "\n";
    if (in_array('--check', $argv, true)) {
        if (!is_file($path) || str_replace("\r\n", "\n", file_get_contents($path)) !== $body) {
            throw new RuntimeException("Inventario desactualizado en $name");
        }
    } elseif (file_put_contents($path, $body) === false) {
        throw new RuntimeException("Error al escribir $name");
    }
}

function headerIndex(string $title, string $note): string {
    return "# $title\n\n[Índice](../README.md) · [Generador](../inventario.php)\n\n$note\n\n";
}

function linkSource(string $path, string $label = ''): string {
    return '[' . ($label ?: $path) . '](../../../' . str_replace(' ', '%20', $path) . ')';
}

function fieldList(array $items): string {
    $names = [];
    foreach ($items as $k => $v) {
        $names[] = is_int($k) ? $v : $k . (is_array($v) ? (empty($v['required']) && isset($v['required']) ? '?' : '') . ' ' . ($v['type'] ?? '') : '');
    }
    return implode(', ', $names);
}

/** Recorta un handler por tokens sin mezclar los campos de otras acciones del archivo. */
function handlerInputs(string $file, string $callback): string {
    $tokens = token_get_all(file_get_contents($file));
    $inside = false;
    $opened = false;
    $depth = 0;
    $block = '';
    foreach ($tokens as $i => $t) {
        if (!$inside && is_array($t) && $t[0] === T_FUNCTION) {
            $j = $i + 1;
            while (isset($tokens[$j]) && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                ++$j;
            }
            $inside = $callback === 'anónima' ? $tokens[$j] === '(' : ($tokens[$j][1] ?? '') === $callback;
        }
        if (!$inside) {
            continue;
        }
        if ($t === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN,T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $opened = true;
            ++$depth;
        }
        if ($t === '}' && $opened && --$depth === 0) {
            break;
        }
        if (!is_array($t) || !in_array($t[0], [T_COMMENT,T_DOC_COMMENT,T_INLINE_HTML], true)) {
            $block .= is_array($t) ? $t[1] : $t;
        }
    }
    preg_match_all('~\$_(GET|POST|REQUEST|FILES)\s*(?:\[\s*[\'"]([\w-]+)[\'"]\s*\])?|\bbsc_workshops_input\(\s*[\'"](\w+)[\'"]~', $block, $inputs, PREG_SET_ORDER);
    $fields = [];
    foreach ($inputs as $item) {
        $fields[$item[1] ?: 'POST'][$item[3] ?? $item[2] ?? '*'] = true;
    }
    $result = [];
    foreach ($fields as $type => $names) {
        $result[] = $type . ' ' . implode(', ', array_keys($names));
    }
    return implode(' · ', $result) ?: '—';
}

use BSC\Chat\Http\Routes;
$base = (new ReflectionClass(Routes::class))->getConstant('OPERATIONS');
$routes = Routes::discover(realpath($chat), true);
if ($routes['rejected']) {
    throw new RuntimeException(json_encode($routes['rejected'], JSON_UNESCAPED_UNICODE));
}
$all = [];
foreach ($base as $op => [$method, $path, $capability, $schema, $status]) {
    $query = [];
    foreach (['cursor'=>'abc','limit'=>1,'channel'=>'whatsapp','state'=>'bot','query'=>'abc','mine'=>'1','before'=>1,'status'=>'pending','sync'=>'start'] as $key => $value) {
        if (Routes::valid_query($op, [$key => $value])) {
            $query[] = $key;
        }
    }
    $all[$op] = compact('method', 'path', 'capability', 'schema', 'status', 'query');
}
$all += $routes['accepted'];
ksort($all);
$summary = count($base) . ' operaciones base y ' . count($routes['accepted']) . ' de descriptores aceptados';
$out = headerIndex('Rutas de conversaciones', "$summary por Routes::discover con resolvedor permitido. Prefijo actual /wp-json/bsc-chat/v1 y destino propuesto /api/v1/chat. Conservar método, sufijo y operación. Declaración no garantiza conexión en Module ni activación. Consultar los [contratos](../../chat-bsc/API.md) y la fuente para validaciones, parámetros base y permisos adicionales. ? indica campo explícitamente opcional. Los webhooks se registran aparte.");
$out .= "| Operación | Método y sufijo | Capacidad o guardia | Cuerpo o esquema | Consulta declarada | Éxito | Fuente |\n|---|---|---|---|---|---|---|\n";
$seen = [];
foreach ($all as $op => $r) {
    $key = $r['method'] . ' ' . $r['path'];
    if (isset($seen[$key])) {
        throw new RuntimeException($key);
    }
    $seen[$key] = true;
    $access = $r['capability'] ?: 'Pública · ' . basename(str_replace('\\', '/', $r['guard']));
    $body = $r['schema'] ?: fieldList($r['body'] ?? []);
    $file = isset($r['file']) ? 'routes/' . $r['file'] : 'src/Http/Routes.php';
    $out .= "| $op | " . chr(96) . $key . chr(96) . " | $access | $body | " . fieldList($r['query'] ?? []) . " | {$r['status']} | " . linkSource('plugins/bsc-chat/' . $file, basename($file)) . " |\n";
}
foreach (['whatsapp', 'instagram'] as $channel) {
    foreach (['GET' => 'Reto', 'POST' => 'Firma y cuenta'] as $verb => $guard) {
        $out .= "| Meta | $verb /webhooks/$channel | $guard | " . ($verb === 'POST' ? 'Sobre de Meta' : '—') . ' | ' . ($verb === 'GET' ? 'hub.*' : '—') . ' | 200 | ' . linkSource('plugins/bsc-chat/src/Http/WebhookController.php', 'WebhookController') . " |\n";
    }
}
saveIndex('chat', $out);

$paths = glob('*.php');
foreach (['admin','components','emails','helpers','inc','includes','js','plugins','scripts','template-parts','woocommerce'] as $dir) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = str_replace('\\', '/', $file->getPathname());
        if (preg_match('~/(vendor|node_modules|tests|seeds|generated|assets/app)/~', $path) || !preg_match('~\.(php|jsx?)$~', $path)) {
            continue;
        }
        $paths[] = $path;
    }
}
sort($paths);
$files = $hooks = $actions = $keys = [];
foreach ($paths as $path) {
    if ($path === 'phpstan-bootstrap.php') {
        continue;
    }
    $section = str_contains($path, '/') ? explode('/', $path)[0] : 'tema';
    if ($section === 'plugins') {
        $section = explode('/', $path)[1];
        if ($section === 'bsc-chat') {
            $section .= '/' . explode('/', preg_replace('~^plugins/bsc-chat/(src/)?~', '', $path))[0];
        }
    }
    if (!str_ends_with($path, '.php')) {
        $files[$section][$path] = 'Interfaz JS';
        continue;
    }
    $code = '';
    foreach (token_get_all(file_get_contents($path)) as $t) {
        $code .= !is_array($t) ? $t : (in_array($t[0], [T_COMMENT,T_DOC_COMMENT,T_INLINE_HTML], true) ? "\n" : $t[1]);
    }
    preg_match_all('~\bfunction\s+&?(\w+)\s*\(~', $code, $functions);
    $files[$section][$path] = implode(', ', array_unique($functions[1])) ?: 'Plantilla, declaración o arranque';
    preg_match_all('~\b(add_action|add_filter|add_shortcode)\s*\(\s*([\'"])([\w./:-]+)\2\s*(\.\s*self::ACTION\s*)?,\s*(?:[\'"](\w+)[\'"]|array\(\s*[^,]+,\s*[\'"](\w+)[\'"]|((?:static\s+)?(?:function|fn)\b))~', $code, $matches, PREG_SET_ORDER);
    foreach ($matches as $m) {
        $name = $m[3];
        if ($m[4] && preg_match("~const ACTION\\s*=\\s*'(\w+)'~", $code, $a)) {
            $name .= $a[1];
        }
        $callback = ($m[5] ?? '') ?: (($m[6] ?? '') ?: 'anónima');
        $hooks[$name][] = [$m[1], $path, $callback];
        if (preg_match('~^(wp_ajax|admin_post)_(nopriv_)?(.+)$~', $name, $parts)) {
            $actions[$parts[1] . ' ' . $parts[3]][$parts[2] ? 'invitado' : 'sesión'] = [$path, $callback];
        }
    }
    preg_match_all('~\b(?:get|add|update|delete)_(option|site_option|theme_mod)\s*\(\s*[\'"]([\w-]+)[\'"]|\b(?:get|add|update|delete)_(user_meta|post_meta|term_meta|comment_meta)\s*\(\s*[^,\n]+,\s*[\'"]([\w-]+)[\'"]|->(?:get_meta|update_meta_data|add_meta_data|delete_meta_data)\s*\(\s*[\'"]([\w-]+)[\'"]|[\'"](_bsc_[\w-]+)[\'"]~', $code, $matches, PREG_SET_ORDER);
    foreach ($matches as $m) {
        $source = $m[1] ?: (($m[3] ?? '') ?: (isset($m[6]) ? 'literal BSC' : 'objeto Woo'));
        $keys[end($m)][$source][$path] = true;
    }
}
ksort($files);
$out = headerIndex('Directorio del código', 'Archivos del tema y módulos con funciones y métodos nombrados, incluidos privados. Los archivos JS se enumeran sin analizar su contenido. Se excluyen pruebas, semillas, dependencias, generated, assets/app y arranque de PHPStan. Una declaración puede estar inactiva.');
foreach ($files as $section => $entries) {
    $out .= "## $section\n\n";
    foreach ($entries as $path => $names) {
        $out .= '- ' . linkSource($path) . ' — ' . $names . "\n";
    }
    $out .= "\n";
}
saveIndex('codigo', $out);
ksort($keys);
$out = headerIndex('Claves de persistencia', 'Referencias literales de opciones, metadatos y candidatos _bsc_ en PHP. Algunos son prefijos, claves transitorias o identificadores internos. Verificar las claves por constante, calculadas y serializadas antes del ETL. Se omiten valores.');
$out .= "| Nombre | Uso | Ejemplo de fuente por uso |\n|---|---|---|\n";
foreach ($keys as $name => $sources) {
    if (count($sources) > 1) {
        unset($sources['literal BSC']);
    }
    $links = array_map(static fn($paths) => linkSource(array_key_first($paths), basename(array_key_first($paths))), $sources);
    $out .= '| ' . chr(96) . $name . chr(96) . ' | ' . implode(', ', array_keys($sources)) . ' | ' . implode(', ', $links) . " |\n";
}
saveIndex('claves', $out);
ksort($hooks);
$out = headerIndex('Eventos y extensiones', 'Registros PHP reconocibles de acciones, filtros y shortcodes. Incluye ramas condicionales. No evalúa registros dinámicos ni el orden efectivo. Ver también [acciones HTTP](acciones.md) y [procesos de fondo](../operacion.md).');
$out .= "| Evento | Registro | Función o método | Fuente |\n|---|---|---|---|\n";
foreach ($hooks as $name => $items) {
    foreach ($items as [$type, $path, $callback]) {
        $out .= "| $name | $type | $callback | " . linkSource($path) . " |\n";
    }
}
saveIndex('eventos', $out);
ksort($actions);
$out = headerIndex('Acciones WordPress', 'wp_ajax usa /wp-admin/admin-ajax.php y admin_post usa /wp-admin/admin-post.php. El nombre se pasa en action. La columna de acceso refleja la inscripción del hook, antes de nonce, sesión, permisos y controles por objeto. [Equivalencias propuestas](../api.md).');
$out .= "Los campos son lecturas directas reconocidas en el callback, no su esquema completo. * indica el conjunto o una clave dinámica, — remite a validación indirecta o sin campos detectados. Revisar helpers, nonces y cabeceras en el código.\n\n";
$out .= "| Transporte | Acción | Registro | Callback | Campos detectados | Fuente |\n|---|---|---|---|---|---|\n";
foreach ($actions as $id => $types) {
    [$type, $name] = explode(' ', $id);
    [$path, $callback] = current($types);
    $fields = handlerInputs($path, $name === 'bsc_filter_products' ? 'handle_request' : $callback);
    $out .= "| $type | $name | " . implode(', ', array_keys($types)) . " | $callback | $fields | " . linkSource($path) . " |\n";
}
saveIndex('acciones', $out);
echo $summary . ', ' . count($actions) . ' acciones, ' . count($keys) . ' claves y ' . count($hooks) . " nombres de hooks.\n";
