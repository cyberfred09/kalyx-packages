<?php
declare(strict_types=1);

/**
 * Herramienta del catálogo de paquetes de KALYX (formato kalyx_catalog 1, kxpkg 1).
 *
 *   php tools/catalogo.php check                  comprueba index.json y todos los paquetes
 *   php tools/catalogo.php add <archivo.kxpkg>    copia el paquete a packages/<nombre>/ y lo añade al índice
 *
 * Las mismas reglas que aplica KALYX al leer el catálogo (PackageCatalog::parseIndex) y al importar
 * un paquete (PackageFile::parse), más las de este catálogo: solo paquetes firmados, cada uno en
 * packages/<nombre>/<nombre>-<versión>.kxpkg y servido desde este mismo repositorio.
 */

const OWNER_REPO = 'cyberfred09/kalyx-packages';
const BRANCH = 'main';
const BASE_URL = 'https://raw.githubusercontent.com/' . OWNER_REPO . '/' . BRANCH . '/';
const NAME = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';
const VERSION = '/^\d{1,4}\.\d{1,4}\.\d{1,4}$/';
const MAX_BYTES = 2 * 1024 * 1024;
const MAX_JSON = 6 * 1024 * 1024;
const MAX_ENTRIES = 500;
const MANIFEST_KEYS = ['name', 'title', 'version', 'description', 'author', 'kalyx', 'created_at', 'files'];

$root = dirname(__DIR__);
$errors = [];

function canonical(array $manifest): string
{
    $sort = static function (mixed $v) use (&$sort): mixed {
        if (!is_array($v)) {
            return $v;
        }
        if (!array_is_list($v)) {
            ksort($v, SORT_STRING);
        }
        return array_map($sort, $v);
    };
    return (string) json_encode($sort($manifest), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/** @return array{manifest: array<string, mixed>, signer: ?string, sha256: string} */
function readPackage(string $file): array
{
    $raw = (string) @file_get_contents($file);
    if ($raw === '' || strlen($raw) > MAX_BYTES || !str_starts_with($raw, "\x1f\x8b")) {
        throw new RuntimeException('no es un .kxpkg (gzip) o supera 2 MB');
    }
    $json = @gzdecode($raw, MAX_JSON);
    $data = is_string($json) ? json_decode($json, true, 64) : null;
    if (!is_array($data) || array_keys($data) !== ['kxpkg', 'manifest', 'files', 'signature'] || $data['kxpkg'] !== 1) {
        throw new RuntimeException('formato kxpkg desconocido');
    }
    $m = $data['manifest'];
    if (!is_array($m) || array_diff(array_keys($m), MANIFEST_KEYS) !== [] || !is_array($m['files'] ?? null)) {
        throw new RuntimeException('manifiesto no válido');
    }
    foreach (['name', 'title', 'version'] as $k) {
        if (!is_string($m[$k] ?? null) || trim($m[$k]) === '') {
            throw new RuntimeException("falta «{$k}» en el manifiesto");
        }
    }
    if (preg_match(NAME, $m['name']) !== 1 || preg_match(VERSION, $m['version']) !== 1) {
        throw new RuntimeException('nombre o versión no válidos');
    }
    $files = $data['files'];
    if (!is_array($files) || $files === []) {
        throw new RuntimeException('sin archivos');
    }
    ksort($files, SORT_STRING);
    $listed = $m['files'];
    ksort($listed, SORT_STRING);
    if (array_keys($files) !== array_keys($listed)) {
        throw new RuntimeException('los archivos no coinciden con el manifiesto');
    }
    foreach ($files as $path => $content) {
        if (!is_string($content) || !hash_equals((string) $listed[$path], hash('sha256', $content))) {
            throw new RuntimeException("el archivo {$path} no coincide con su huella");
        }
    }
    $sig = $data['signature'];
    $signer = null;
    if ($sig !== null) {
        $bytes = is_array($sig) ? base64_decode((string) ($sig['sig'] ?? ''), true) : false;
        $key = is_array($sig) ? (string) ($sig['key'] ?? '') : '';
        if (!is_array($sig) || array_keys($sig) !== ['alg', 'key', 'sig'] || $sig['alg'] !== 'ed25519' || preg_match('/^[a-f0-9]{64}$/', $key) !== 1
            || !is_string($bytes) || strlen($bytes) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached($bytes, "kxpkg-v1\n" . canonical($m), (string) hex2bin($key))) {
            throw new RuntimeException('la firma no es válida');
        }
        $signer = $key;
    }
    return ['manifest' => $m, 'signer' => $signer, 'sha256' => hash('sha256', $raw)];
}

function relativePath(array $m): string
{
    return 'packages/' . $m['name'] . '/' . $m['name'] . '-' . $m['version'] . '.kxpkg';
}

/** @return array<string, mixed> */
function loadIndex(string $root): array
{
    $index = json_decode((string) file_get_contents($root . '/index.json'), true, 16);
    if (!is_array($index) || ($index['kalyx_catalog'] ?? null) !== 1 || !is_array($index['packages'] ?? null) || !array_is_list($index['packages'])) {
        throw new RuntimeException('index.json: falta "kalyx_catalog": 1 o la lista "packages"');
    }
    return $index;
}

function saveIndex(string $root, array $index): void
{
    usort($index['packages'], static fn (array $a, array $b): int => [$a['name'], $a['version']] <=> [$b['name'], $b['version']]);
    file_put_contents($root . '/index.json', json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
}

$cmd = $argv[1] ?? '';
try {
    if ($cmd === 'add' && isset($argv[2])) {
        $pkg = readPackage($argv[2]);
        $m = $pkg['manifest'];
        if ($pkg['signer'] === null) {
            throw new RuntimeException('este catálogo solo admite paquetes firmados (Agente de desarrollo → Firma de los paquetes)');
        }
        $index = loadIndex($root);
        foreach ($index['packages'] as $p) {
            if ($p['name'] === $m['name'] && $p['version'] === $m['version']) {
                throw new RuntimeException("{$m['name']} {$m['version']} ya está en el catálogo: sube la versión al exportarlo");
            }
        }
        $rel = relativePath($m);
        @mkdir(dirname($root . '/' . $rel), 0755, true);
        copy($argv[2], $root . '/' . $rel);
        $index['packages'][] = ['name' => $m['name'], 'title' => trim($m['title']), 'version' => $m['version'],
            'description' => trim((string) ($m['description'] ?? '')), 'author' => trim((string) ($m['author'] ?? '')),
            'url' => BASE_URL . $rel, 'sha256' => $pkg['sha256'], 'public_key' => $pkg['signer']];
        saveIndex($root, $index);
        printf("Añadido %s %s (firmante %s)\n", $m['name'], $m['version'], strtoupper(implode(' ', str_split(substr(hash('sha256', $pkg['signer']), 0, 20), 4))));
        exit(0);
    }
    if ($cmd !== 'check') {
        fwrite(STDERR, "Uso: php tools/catalogo.php check | add <archivo.kxpkg>\n");
        exit(2);
    }
    $index = loadIndex($root);
    if (count($index['packages']) > MAX_ENTRIES) {
        $errors[] = 'más de ' . MAX_ENTRIES . ' paquetes';
    }
    $seen = [];
    $listedFiles = [];
    foreach ($index['packages'] as $i => $p) {
        $at = "packages[{$i}]";
        foreach (['name' => 60, 'title' => 150, 'version' => 14, 'url' => 500, 'sha256' => 64, 'description' => 1000, 'author' => 100] as $k => $max) {
            $required = !in_array($k, ['description', 'author'], true);
            if (!is_string($p[$k] ?? null) || ($required && trim($p[$k]) === '') || mb_strlen($p[$k]) > $max) {
                $errors[] = "{$at}.{$k}: falta o supera {$max} caracteres";
                continue 2;
            }
        }
        $id = $p['name'] . '@' . $p['version'];
        if (isset($seen[$id])) {
            $errors[] = "{$at}: {$id} repetido";
        }
        $seen[$id] = true;
        if (preg_match('/^[a-f0-9]{64}$/', (string) ($p['public_key'] ?? '')) !== 1) {
            $errors[] = "{$at}: public_key obligatoria (64 hex): solo paquetes firmados";
            continue;
        }
        $rel = 'packages/' . $p['name'] . '/' . $p['name'] . '-' . $p['version'] . '.kxpkg';
        if ($p['url'] !== BASE_URL . $rel) {
            $errors[] = "{$at}.url: tiene que ser " . BASE_URL . $rel;
            continue;
        }
        $listedFiles[$rel] = true;
        try {
            $pkg = readPackage($root . '/' . $rel);
        } catch (RuntimeException $e) {
            $errors[] = "{$rel}: " . $e->getMessage();
            continue;
        }
        if ($pkg['sha256'] !== $p['sha256']) {
            $errors[] = "{$at}.sha256 no coincide con {$rel}";
        }
        if ($pkg['signer'] !== $p['public_key']) {
            $errors[] = "{$at}.public_key no es la del firmante del paquete";
        }
        if ($pkg['manifest']['name'] !== $p['name'] || $pkg['manifest']['version'] !== $p['version']) {
            $errors[] = "{$at}: nombre o versión distintos de los del paquete";
        }
    }
    $all = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/packages', FilesystemIterator::SKIP_DOTS));
    foreach ($all as $file) {
        $rel = str_replace('\\', '/', substr((string) $file, strlen($root) + 1));
        if ($rel === 'packages/.gitkeep') {
            continue;
        }
        if (!isset($listedFiles[$rel])) {
            $errors[] = "{$rel}: no está en index.json (o el nombre del archivo no es <nombre>-<versión>.kxpkg)";
        }
    }
} catch (RuntimeException $e) {
    $errors[] = $e->getMessage();
}
if ($errors !== []) {
    fwrite(STDERR, "Errores:\n- " . implode("\n- ", $errors) . "\n");
    exit(1);
}
printf("Catálogo correcto: %d paquetes\n", count($index['packages'] ?? []));
