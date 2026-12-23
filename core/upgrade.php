<?php
/**
 * Core updates: check the marketplace for the latest release and upgrade in place.
 *
 *   php flatbb upgrade:check
 *   php flatbb upgrade            (downloads, verifies, replaces core files, runs schema upgrade)
 *   php flatbb release            (maintainers: build dist/flatbb-<version>.zip + sha256 for publishing)
 *   Admin → Tools → Updates
 *
 * The package replaces index.php, flatbb, core/, app/, assets/, lang/, docs/, the bundled plugins
 * (hello, market) and top-level docs. It never touches data/, uploads/ or other plugins.
 */

function upgrade_endpoint(): string
{
    return rtrim((string)config('market_endpoint', FLATBB_MARKET_ENDPOINT), '/');
}

/** ['version','url','download','sha256'] or ['error' => ...]. Cached for 6 hours unless $force. */
function upgrade_check(bool $force = false): array
{
    $cached = json_decode_array(setting('core_update_cache', ''));
    if (!$force && !empty($cached['checked_at']) && now() - (int)$cached['checked_at'] < 21600) return $cached;
    $body = upgrade_http_get(upgrade_endpoint() . '/core/latest', 65536, $error);
    if ($body === null) return ['error' => $error ?? 'unreachable', 'checked_at' => now()];
    $d = json_decode_array($body);
    $info = ['version' => (string)($d['version'] ?? ''), 'url' => (string)($d['url'] ?? ''), 'download' => (string)($d['download'] ?? ''), 'sha256' => (string)($d['sha256'] ?? ''), 'checked_at' => now()];
    if (!preg_match('/^\d+\.\d+\.\d+$/', $info['version'])) return ['error' => 'bad response', 'checked_at' => now()];
    save_settings(['core_update_cache' => json_encode_value($info)]);
    return $info;
}

function upgrade_available(): ?array
{
    $i = json_decode_array(setting('core_update_cache', ''));
    return !empty($i['version']) && version_compare((string)$i['version'], FLATBB_VERSION, '>') ? $i : null;
}

function upgrade_http_get(string $url, int $max_bytes, ?string &$error = null): ?string
{
    if (!function_exists('curl_init')) { $error = 'curl extension missing'; return null; }
    if (http_self_request_blocked($url)) { $error = 'self request skipped on the dev server'; return null; }
    $ch = curl_init($url);
    // The update check reports the site URL and version so the project can count installs (like WordPress does).
    // Opt out with 'phone_home' => false in data/config.php; then only the generic user agent is sent.
    $headers = config('phone_home', true) ? ['X-Flatbb-Site: ' . base_url(), 'X-Flatbb-Version: ' . FLATBB_VERSION] : [];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 120, CURLOPT_USERAGENT => 'flatbb/' . FLATBB_VERSION . ' upgrade', CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0, CURLOPT_HTTPHEADER => $headers, CURLOPT_NOPROGRESS => false, CURLOPT_PROGRESSFUNCTION => static fn($r, $t, $dl): int => $dl > $max_bytes ? 1 : 0]);
    $body = http_exec_prefer_local($ch, $url);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    if ($body === false || $status >= 400) { $error = $err !== '' ? $err : 'HTTP ' . $status; return null; }
    return (string)$body;
}

/** Files and directories replaced by an upgrade (relative to ROOT). */
function upgrade_paths(): array
{
    return ['index.php', 'flatbb', '.htaccess', 'nginx.conf.example', 'CLAUDE.md', 'AGENTS.md', 'README.md', 'LICENSE', 'LICENSING.md', 'CONTRIBUTING.md', 'Dockerfile', 'docker-compose.yml', '.dockerignore', 'docker', 'core', 'app', 'assets', 'lang', 'docs', 'plugins/hello', 'plugins/market', 'plugins/nav_menu', '.claude', 'tests'];
}

/**
 * Official plugins the release package carries, off until an administrator enables them (Admin → Plugins): small, stable,
 * no outside services. A new install has them at hand; an upgrade adds the ones a site does not have yet and never touches
 * one it already has (the marketplace keeps that one up to date).
 */
function upgrade_bundled_plugins(): array
{
    return ['featured', 'lightbox', 'report', 'seo_meta', 'share'];
}

/**
 * Download and apply the latest release (or a given zip file). Returns the new version string.
 * Throws RuntimeException with a user-readable message; the site is only modified after the package was verified.
 */
function upgrade_apply(?string $zip_file = null, ?callable $log = null): string
{
    $log ??= static function (string $s): void {};
    if (!class_exists('ZipArchive')) throw new RuntimeException('The zip PHP extension is required');
    $info = null;
    if ($zip_file === null) {
        $info = upgrade_check(true);
        if (!empty($info['error'])) throw new RuntimeException('Update check failed: ' . $info['error']);
        if (version_compare((string)$info['version'], FLATBB_VERSION, '<=')) throw new RuntimeException('Already up to date (' . FLATBB_VERSION . ')');
        if ($info['download'] === '') throw new RuntimeException('The release has no download URL');
        $log('Downloading ' . $info['download']);
        $body = upgrade_http_get((string)$info['download'], 50 * 1048576, $error);
        if ($body === null) throw new RuntimeException('Download failed: ' . $error);
        $zip_file = CACHE_DIR . '/flatbb-' . $info['version'] . '.zip';
        file_put_contents($zip_file, $body, LOCK_EX);
        if ($info['sha256'] !== '' && !hash_equals(strtolower((string)$info['sha256']), hash_file('sha256', $zip_file))) { @unlink($zip_file); throw new RuntimeException('Checksum mismatch, download discarded'); }
    }
    if (!is_file($zip_file)) throw new RuntimeException('Package not found: ' . $zip_file);
    $tmp = CACHE_DIR . '/upgrade_' . random_token(4);
    @mkdir($tmp, 0755, true);
    $zip = new ZipArchive();
    if ($zip->open($zip_file) !== true) throw new RuntimeException('Invalid zip');
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $n = (string)$zip->getNameIndex($i);
        if (str_contains($n, '..')) { $zip->close(); throw new RuntimeException('Unsafe path in package: ' . $n); }
    }
    $zip->extractTo($tmp);
    $zip->close();
    // the package root may be the files directly or a single folder such as flatbb/
    $root = $tmp;
    if (!is_file($root . '/index.php') && !is_file($root . '/core/boot.php')) {
        foreach (glob($tmp . '/*', GLOB_ONLYDIR) ?: [] as $d) if (is_file($d . '/core/boot.php')) { $root = $d; break; }
    }
    if (!is_file($root . '/core/boot.php') || !is_file($root . '/index.php')) { upgrade_rmdir($tmp); throw new RuntimeException('Package does not look like a flatbb release'); }
    $new_version = '';
    if (preg_match("/define\('FLATBB_VERSION',\s*'([^']+)'\)/", (string)file_get_contents($root . '/core/boot.php'), $m)) $new_version = $m[1];
    if ($new_version === '') { upgrade_rmdir($tmp); throw new RuntimeException('Cannot read the version of the package'); }
    if ($info === null && version_compare($new_version, FLATBB_VERSION, '<')) { upgrade_rmdir($tmp); throw new RuntimeException('Package ' . $new_version . ' is older than the installed ' . FLATBB_VERSION); }
    // writable check before touching anything
    foreach (upgrade_paths() as $rel) {
        $target = ROOT . '/' . $rel;
        if (file_exists($target) && !is_writable($target)) { upgrade_rmdir($tmp); throw new RuntimeException('Not writable: ' . $rel); }
    }
    $log('Installing ' . $new_version);
    $backup = DATA_DIR . '/backup-' . FLATBB_VERSION . '-' . date('Ymd-His');
    @mkdir($backup, 0755, true);
    $done = []; // rel => whether it existed before, for the way back
    try {
        foreach (upgrade_paths() as $rel) {
            $from = $root . '/' . $rel;
            $to = ROOT . '/' . $rel;
            if (!file_exists($from)) continue;
            $had = file_exists($to);
            if ($had) upgrade_copy($to, $backup . '/' . $rel);
            $done[$rel] = $had;
            if ($had) upgrade_rmdir($to); // also removes a stray directory where a file is expected (or vice versa)
            if (file_exists($to)) throw new RuntimeException('Cannot replace ' . $rel . ': a file in it is in use');
            upgrade_copy($from, $to);
        }
    } catch (Throwable $e) {
        upgrade_restore($done, $backup);
        upgrade_rmdir($tmp);
        $log('The previous files were put back.');
        throw new RuntimeException($e->getMessage() . '. The previous files were put back; nothing was upgraded.');
    }
    foreach (upgrade_bundled_plugins() as $id) { // a bundled plugin arrives only where the site has none of that id
        if (is_dir($root . '/plugins/' . $id) && !file_exists(ROOT . '/plugins/' . $id)) {
            try { upgrade_copy($root . '/plugins/' . $id, ROOT . '/plugins/' . $id); $log('Added the plugin ' . $id . ' (off until you enable it)'); }
            catch (Throwable $e) { $log('Could not add the plugin ' . $id . ': ' . $e->getMessage()); }
        }
    }
    upgrade_rmdir($tmp);
    foreach (upgrade_keep_language_packs($backup . '/lang', ROOT . '/lang') as $file) $log('Kept the language pack lang/' . $file);
    foreach (upgrade_keep_language_edits($backup . '/lang', ROOT . '/lang', $backup . '/core/lang_sums.json') as $file => $n) $log('Kept your ' . $n . ' changed texts in lang/' . $file);
    foreach (upgrade_keep_own_files($backup . '/assets', ROOT . '/assets') as $file) $log('Kept your file assets/' . $file);
    $log('Backup of the previous files: ' . $backup);
    // finish: caches. This process still runs the old code, so the schema is brought up to date by app_boot() on the first request
    // with the new code (SCHEMA_VERSION differs from the stored one); schema_install() here only covers helpers that already exist.
    schema_install();
    foreach (glob(CACHE_DIR . '/*') ?: [] as $f) if (is_file($f) && !str_starts_with(basename($f), 'plugins.')) @unlink($f);
    plugin_sync();
    save_settings(['stats_cache' => '', 'core_update_cache' => '']);
    upgrade_opcache_invalidate(); // only the files just replaced: a full opcache_reset() under load crashed PHP 8.4 workers (live, 0.2.3)
    fire('upgrade.after_apply', ['from' => FLATBB_VERSION, 'to' => $new_version]);
    return $new_version;
}

/** Tell the opcode cache that the PHP files of the upgraded paths changed. Returns how many it dropped. */
function upgrade_opcache_invalidate(): int
{
    if (!function_exists('opcache_invalidate')) return 0;
    $n = 0;
    foreach (upgrade_paths() as $rel) {
        $path = ROOT . '/' . $rel;
        $files = is_dir($path) ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)) : (is_file($path) ? [new SplFileInfo($path)] : []);
        foreach ($files as $f) {
            if ($f->isFile() && (str_ends_with($f->getFilename(), '.php') || $f->getFilename() === 'flatbb') && @opcache_invalidate($f->getPathname(), true)) $n++;
        }
    }
    return $n;
}

/**
 * lang/ is replaced as a whole: put back the packs the release does not ship (a site's own translation, lang/bg.php).
 * A pack the release does ship is the release's. Returns the file names put back.
 */
function upgrade_keep_language_packs(string $old_dir, string $new_dir): array
{
    $kept = [];
    foreach (glob($old_dir . '/*.php') ?: [] as $file) {
        $name = basename($file);
        if (!preg_match('/^[a-z]{2}(-[a-z]{2})?\.php$/', $name) || file_exists($new_dir . '/' . $name)) continue;
        if (@copy($file, $new_dir . '/' . $name)) $kept[] = $name;
    }
    return $kept;
}

/** Checksum of a language pack, the same whatever line endings an FTP program left in it. */
function upgrade_pack_sum(string $file): string
{
    return sha1(str_replace("\r\n", "\n", (string)@file_get_contents($file)));
}

/**
 * A pack the release ships, edited on this site (by hand, by a translation plugin): the site's texts go into the new pack, which
 * brings the new strings. Whether a pack was edited is read from core/lang_sums.json, the checksums of the packs as the previous
 * release shipped them; without that file nothing is known and the release's packs stay. Returns file name => texts kept.
 */
function upgrade_keep_language_edits(string $old_dir, string $new_dir, string $sums_file): array
{
    $kept = [];
    foreach (is_file($sums_file) ? json_decode_array((string)file_get_contents($sums_file)) : [] as $name => $sum) {
        $name = (string)$name;
        $old = $old_dir . '/' . $name;
        $new = $new_dir . '/' . $name;
        if (!preg_match('/^[a-z]{2}(-[a-z]{2})?\.php$/', $name) || !is_file($old) || !is_file($new) || upgrade_pack_sum($old) === (string)$sum) continue;
        if (function_exists('opcache_invalidate')) @opcache_invalidate($new, true); // the file was replaced a moment ago
        try {
            $mine = (static fn(string $f): array => (array)(include $f))($old);
            $next = (static fn(string $f): array => (array)(include $f))($new);
        } catch (Throwable) {
            continue; // a pack that does not parse was not in use either
        }
        $n = 0;
        foreach ($mine as $k => $v) {
            if (!is_string($v) || $v === '' || ($next[$k] ?? null) === $v) continue;
            $next[$k] = $v;
            $n++;
        }
        if ($n > 0 && @file_put_contents($new, lang_pack_php(substr($name, 0, -4), $next), LOCK_EX) !== false) $kept[$name] = $n;
    }
    return $kept;
}

/**
 * assets/ is replaced as a whole too: put back the files a site added there itself (assets/custom.css, a font, a picture),
 * any depth, those the release does not ship. A file the release ships is the release's; PHP files are never put back.
 * Returns the paths put back, relative to assets/.
 */
function upgrade_keep_own_files(string $old_dir, string $new_dir): array
{
    if (!is_dir($old_dir)) return [];
    $kept = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($old_dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile()) continue;
        $rel = ltrim(str_replace('\\', '/', substr($f->getPathname(), strlen($old_dir))), '/');
        if ($rel === '' || str_ends_with(strtolower($rel), '.php') || file_exists($new_dir . '/' . $rel)) continue;
        $to = $new_dir . '/' . $rel;
        if (!is_dir(dirname($to))) @mkdir(dirname($to), 0755, true);
        if (@copy($f->getPathname(), $to)) $kept[] = $rel;
    }
    sort($kept);
    return $kept;
}

/** Put back what an interrupted upgrade replaced: every path in $done from the backup (a path that did not exist before goes). */
function upgrade_restore(array $done, string $backup, string $root = ROOT): void
{
    foreach ($done as $rel => $had) {
        $to = $root . '/' . $rel;
        try {
            upgrade_rmdir($to);
            if ($had && file_exists($backup . '/' . $rel)) upgrade_copy($backup . '/' . $rel, $to);
        } catch (Throwable) {
            // keep going: every other path is still put back; the backup folder holds this one
        }
    }
}

function upgrade_copy(string $from, string $to): void
{
    if (is_file($from)) { @mkdir(dirname($to), 0755, true); if (!@copy($from, $to)) throw new RuntimeException('Cannot write ' . (str_starts_with($to, ROOT . '/') ? substr($to, strlen(ROOT) + 1) : $to)); return; }
    @mkdir($to, 0755, true);
    foreach (scandir($from) ?: [] as $e) {
        if ($e === '.' || $e === '..') continue;
        upgrade_copy($from . '/' . $e, $to . '/' . $e);
    }
}

function upgrade_rmdir(string $dir): void
{
    if (!is_dir($dir)) { upgrade_unlink($dir); return; }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') continue;
        upgrade_rmdir($dir . '/' . $e);
    }
    @rmdir($dir);
}

/**
 * Remove a file. On Windows the running script stays open (index.php under php-cgi, flatbb on the command line): deleting it
 * only marks it, its name stays taken until the process ends and the new file cannot be written. Moving it aside first frees
 * the name at once; the moved copy goes when the process ends (or with the next cache clear).
 */
function upgrade_unlink(string $file): void
{
    if (!file_exists($file) && !is_link($file)) return;
    if (PHP_OS_FAMILY === 'Windows') {
        if (!is_dir(CACHE_DIR)) @mkdir(CACHE_DIR, 0755, true);
        foreach ([CACHE_DIR . '/old-' . random_token(6) . '-' . basename($file), $file . '.old-' . random_token(6)] as $aside) { // data/ may sit on another drive
            if (@rename($file, $aside)) { @unlink($aside); return; }
        }
    }
    @unlink($file);
}

/** Maintainers: build dist/flatbb-<version>.zip from this checkout and print its sha256. */
function upgrade_build_release(): array
{
    if (!class_exists('ZipArchive')) throw new RuntimeException('zip extension missing');
    $dist = ROOT . '/dist';
    @mkdir($dist, 0755, true);
    $file = $dist . '/flatbb-' . FLATBB_VERSION . '.zip';
    @unlink($file);
    $zip = new ZipArchive();
    if ($zip->open($file, ZipArchive::CREATE) !== true) throw new RuntimeException('cannot create ' . $file);
    $top = 'flatbb-' . FLATBB_VERSION . '/'; // versioned folder: moving its contents up never collides with the CLI file named flatbb
    foreach (array_merge(upgrade_paths(), array_map(static fn(string $id): string => 'plugins/' . $id, upgrade_bundled_plugins())) as $rel) {
        $path = ROOT . '/' . $rel;
        if (!file_exists($path)) continue;
        if (is_file($path)) { $zip->addFile($path, $top . $rel); continue; }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $r = str_replace('\\', '/', substr($f->getPathname(), strlen(ROOT) + 1));
            if ($r === 'docs/PLAN.md') continue; // internal planning notes stay out of the public package
            $zip->addFile($f->getPathname(), $top . $r);
        }
    }
    $sums = []; // the packs as shipped: the next upgrade sees which ones a site edited (upgrade_keep_language_edits())
    foreach (glob(ROOT . '/lang/*.php') ?: [] as $f) if (basename($f) !== 'en.php') $sums[basename($f)] = upgrade_pack_sum($f);
    $zip->addFromString($top . 'core/lang_sums.json', json_encode($sums, JSON_PRETTY_PRINT) . "\n");
    $zip->addEmptyDir($top . 'data');
    $zip->addEmptyDir($top . 'uploads');
    $zip->close();
    return ['file' => $file, 'sha256' => hash_file('sha256', $file), 'size' => (int)filesize($file), 'version' => FLATBB_VERSION];
}
