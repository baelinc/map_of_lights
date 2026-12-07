<?php
/**
 * Map of Lights - core bootstrap: config, database, security helpers.
 */
declare(strict_types=1);

define('ROOT', dirname(__DIR__));
// If a folder named "mol_data" exists next to the site folder (outside the web root), it is used instead of ./data
define('DATA_DIR', is_dir(dirname(ROOT) . '/mol_data') ? dirname(ROOT) . '/mol_data' : ROOT . '/data');
define('UPLOAD_DIR', ROOT . '/uploads');

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
date_default_timezone_set('America/Chicago'); // change if you are in another time zone

/* ------------------------------------------------------------------ */
/* Basics                                                              */
/* ------------------------------------------------------------------ */

function e($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443');
}

/** Absolute URL of the site root (works in a sub-folder too). */
function base_url(): string
{
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    if (substr($dir, -6) === '/admin') {
        $dir = substr($dir, 0, -6);
    }
    return (is_https() ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir;
}

function json_out(array $data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function send_security_headers(): void
{
    if (headers_sent()) {
        return;
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(self), camera=(), microphone=()');
    if (is_https()) {
        header('Strict-Transport-Security: max-age=31536000');
    }
    header("Content-Security-Policy: default-src 'self'; "
        . "script-src 'self' https://unpkg.com https://challenges.cloudflare.com; "
        . "style-src 'self' 'unsafe-inline' https://unpkg.com https://fonts.googleapis.com https://cdnjs.cloudflare.com; "
        . "font-src 'self' https://fonts.gstatic.com https://cdnjs.cloudflare.com data:; "
        . "img-src 'self' data: blob: https:; "
        . "connect-src 'self' https://nominatim.openstreetmap.org; "
        . "frame-src https://challenges.cloudflare.com; "
        . "worker-src 'self'; manifest-src 'self'; "
        . "object-src 'none'; base-uri 'self'; form-action 'self'");
}

/* ------------------------------------------------------------------ */
/* Sessions + CSRF                                                     */
/* ------------------------------------------------------------------ */

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('mol_sess');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function csrf_token(): string
{
    start_session();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function csrf_ok(): bool
{
    start_session();
    $sent = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    return is_string($sent) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $sent);
}

function csrf_check(): void
{
    if (!csrf_ok()) {
        http_response_code(403);
        exit('Security check failed. Please go back, refresh the page and try again.');
    }
}

/* ------------------------------------------------------------------ */
/* Config + database                                                   */
/* ------------------------------------------------------------------ */

function config(bool $reload = false): array
{
    static $c = null;
    if ($c === null || $reload) {
        $f = DATA_DIR . '/config.local.php';
        $c = is_file($f) ? (array)(require $f) : [];
    }
    return $c;
}

function installed(): bool
{
    $c = config();
    return !empty($c['db']) && is_file(DATA_DIR . '/' . $c['db']);
}

function secret(): string
{
    return (string)(config()['secret'] ?? 'not-installed');
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $file = DATA_DIR . '/' . (config()['db'] ?? 'lights.sqlite');
        $pdo = new PDO('sqlite:' . $file, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000;');
        migrate($pdo);
    }
    return $pdo;
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function rows(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

function row(string $sql, array $params = []): ?array
{
    $r = q($sql, $params)->fetch();
    return $r === false ? null : $r;
}

function val(string $sql, array $params = [])
{
    $r = q($sql, $params)->fetchColumn();
    return $r === false ? null : $r;
}

/** Adds new tables to an existing database without touching any existing data. */
function migrate(PDO $pdo): void
{
    $v = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
    if ($v < 2) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS notices (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title TEXT NOT NULL DEFAULT '',
            message TEXT NOT NULL DEFAULT '',
            emoji TEXT NOT NULL DEFAULT '🎄',
            style TEXT NOT NULL DEFAULT 'holiday',
            button_text TEXT NOT NULL DEFAULT '',
            button_url TEXT NOT NULL DEFAULT '',
            start_at TEXT NOT NULL DEFAULT '',
            end_at TEXT NOT NULL DEFAULT '',
            frequency TEXT NOT NULL DEFAULT 'session',
            active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )");
        $pdo->exec('PRAGMA user_version = 2');
    }
    if ($v < 3) {
        // owner edit links + change requests (existing rows are untouched)
        $hasDisplays = (bool)$pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='displays'")->fetchColumn();
        if ($hasDisplays) {
            $cols = array_column($pdo->query('PRAGMA table_info(displays)')->fetchAll(), 'name');
            if (!in_array('edit_token_hash', $cols, true)) {
                $pdo->exec("ALTER TABLE displays ADD COLUMN edit_token_hash TEXT NOT NULL DEFAULT ''");
            }
            if (!in_array('edit_token_at', $cols, true)) {
                $pdo->exec("ALTER TABLE displays ADD COLUMN edit_token_at TEXT NOT NULL DEFAULT ''");
            }
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_displays_token ON displays(edit_token_hash)');
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS display_edits (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            display_id INTEGER NOT NULL REFERENCES displays(id) ON DELETE CASCADE,
            status TEXT NOT NULL DEFAULT 'pending',
            payload TEXT NOT NULL DEFAULT '{}',
            note TEXT NOT NULL DEFAULT '',
            ip_hash TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL,
            reviewed_at TEXT
        )");
        $pdo->exec('PRAGMA user_version = 3');
    }
    if ($v < 4) {
        // privacy-friendly analytics: no cookies, no IPs, no personal data
        $pdo->exec("CREATE TABLE IF NOT EXISTS analytics_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            day TEXT NOT NULL,
            type TEXT NOT NULL,
            display_id INTEGER NOT NULL DEFAULT 0,
            visitor TEXT NOT NULL DEFAULT '',
            src TEXT NOT NULL DEFAULT 'direct',
            device TEXT NOT NULL DEFAULT 'desktop'
        )");
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_ae_day ON analytics_events(day, type)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_ae_disp ON analytics_events(display_id, type)');
        $pdo->exec('PRAGMA user_version = 4');
    }
    if ($v < 5) {
        // approximate visitor location + new/returning flag (no IP addresses are stored)
        $have = array_column($pdo->query('PRAGMA table_info(analytics_events)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['country', 'region', 'city', 'county'] as $col) {
            if (!in_array($col, $have, true)) {
                $pdo->exec("ALTER TABLE analytics_events ADD COLUMN $col TEXT NOT NULL DEFAULT ''");
            }
        }
        if (!in_array('is_return', $have, true)) {
            $pdo->exec('ALTER TABLE analytics_events ADD COLUMN is_return INTEGER NOT NULL DEFAULT 0');
        }
        // keyed by a one-way hash of the IP, kept 30 days so the lookup service is called as little as possible
        $pdo->exec("CREATE TABLE IF NOT EXISTS geo_cache (
            ip_hash TEXT PRIMARY KEY, country TEXT NOT NULL DEFAULT '', region TEXT NOT NULL DEFAULT '',
            city TEXT NOT NULL DEFAULT '', county TEXT NOT NULL DEFAULT '', ts INTEGER NOT NULL
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS county_cache (
            k TEXT PRIMARY KEY, county TEXT NOT NULL DEFAULT '', ts INTEGER NOT NULL
        )");
        $pdo->exec('PRAGMA user_version = 5');
    }
    if ($v < 6) {
        // messages sent through the public contact form (kept even if email delivery fails)
        $pdo->exec("CREATE TABLE IF NOT EXISTS messages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL DEFAULT '', email TEXT NOT NULL DEFAULT '', topic TEXT NOT NULL DEFAULT '',
            body TEXT NOT NULL DEFAULT '', ip_hash TEXT NOT NULL DEFAULT '',
            is_read INTEGER NOT NULL DEFAULT 0, emailed INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL
        )");
        $pdo->exec('PRAGMA user_version = 6');
    }
    if ($v < 7) {
        // lets the admin view / re-send the SAME owner edit link (stored encrypted, never in plain text)
        $cols = array_column($pdo->query('PRAGMA table_info(displays)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('edit_token_enc', $cols, true)) {
            $pdo->exec("ALTER TABLE displays ADD COLUMN edit_token_enc TEXT NOT NULL DEFAULT ''");
        }
        $pdo->exec('PRAGMA user_version = 7');
    }
    if ($v < 8) {
        // yearly renewal ("are you decorating again?")
        $cols = array_column($pdo->query('PRAGMA table_info(displays)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['season_confirmed' => 'INTEGER NOT NULL DEFAULT 0', 'renewal_sent_at' => "TEXT NOT NULL DEFAULT ''", 'hidden_by_renewal' => 'INTEGER NOT NULL DEFAULT 0'] as $c => $def) {
            if (!in_array($c, $cols, true)) {
                $pdo->exec("ALTER TABLE displays ADD COLUMN $c $def");
            }
        }
        $pdo->exec('PRAGMA user_version = 8');
    }
    if ($v < 9) {
        // "People's Choice" votes: one per visitor connection per display per season
        $pdo->exec("CREATE TABLE IF NOT EXISTS votes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            display_id INTEGER NOT NULL, season INTEGER NOT NULL, voter TEXT NOT NULL, created_at TEXT NOT NULL,
            UNIQUE(display_id, season, voter)
        )");
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_votes_season ON votes(season, display_id)');
        $pdo->exec('PRAGMA user_version = 9');
    }
    if ($v < 10) {
        // extra photos (JSON list of up to 3 file names) and a link to a video of the show
        $cols = array_column($pdo->query('PRAGMA table_info(displays)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('gallery', $cols, true)) {
            $pdo->exec("ALTER TABLE displays ADD COLUMN gallery TEXT NOT NULL DEFAULT '[]'");
        }
        if (!in_array('video_url', $cols, true)) {
            $pdo->exec("ALTER TABLE displays ADD COLUMN video_url TEXT NOT NULL DEFAULT ''");
        }
        $pdo->exec('PRAGMA user_version = 10');
    }
    if ($v < 11) {
        // two-step login + roles ('admin' = everything, 'moderator' = displays, change requests, messages)
        $cols = array_column($pdo->query('PRAGMA table_info(admins)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['role' => "TEXT NOT NULL DEFAULT 'admin'", 'totp_secret' => "TEXT NOT NULL DEFAULT ''", 'totp_on' => 'INTEGER NOT NULL DEFAULT 0',
                  'recovery' => "TEXT NOT NULL DEFAULT '[]'", 'last_step' => 'INTEGER NOT NULL DEFAULT 0'] as $c => $def) {
            if (!in_array($c, $cols, true)) {
                $pdo->exec("ALTER TABLE admins ADD COLUMN $c $def");
            }
        }
        $pdo->exec('PRAGMA user_version = 11');
    }
    if ($v < 12) {
        $cols = array_column($pdo->query('PRAGMA table_info(notices)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('show_install', $cols, true)) {
            $pdo->exec('ALTER TABLE notices ADD COLUMN show_install INTEGER NOT NULL DEFAULT 0');
        }
        $pdo->exec('PRAGMA user_version = 12');
    }
    if ($v < 13) {
        // animated-show control links (Remote Falcon / PulseMesh)
        $cols = array_column($pdo->query('PRAGMA table_info(displays)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        foreach (['remote_falcon_url', 'pulsemesh_url'] as $c) {
            if (!in_array($c, $cols, true)) {
                $pdo->exec("ALTER TABLE displays ADD COLUMN $c TEXT NOT NULL DEFAULT ''");
            }
        }
        $pdo->exec('PRAGMA user_version = 13');
    }
    if ($v < 14) {
        // messages the admin team sends to display owners
        $pdo->exec('CREATE TABLE IF NOT EXISTS sent_messages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            display_id INTEGER NOT NULL DEFAULT 0,
            to_email TEXT NOT NULL DEFAULT "",
            subject TEXT NOT NULL DEFAULT "",
            body TEXT NOT NULL DEFAULT "",
            sent_by TEXT NOT NULL DEFAULT "",
            reply_to TEXT NOT NULL DEFAULT "",
            mailed INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT ""
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS sent_display ON sent_messages(display_id)');
        $pdo->exec('PRAGMA user_version = 14');
    }
    if ($v < 15) {
        // Facebook Page posts (one row per attempt)
        $pdo->exec('CREATE TABLE IF NOT EXISTS fb_posts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            display_id INTEGER NOT NULL DEFAULT 0,
            fb_post_id TEXT NOT NULL DEFAULT "",
            ok INTEGER NOT NULL DEFAULT 0,
            error TEXT NOT NULL DEFAULT "",
            created_at TEXT NOT NULL DEFAULT ""
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS fb_display ON fb_posts(display_id)');
        $pdo->exec('PRAGMA user_version = 15');
    }
    if ($v < 16) {
        // "trusted" displays: the owner's edits go live without waiting for approval
        $cols = array_column($pdo->query('PRAGMA table_info(displays)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('trusted', $cols, true)) {
            $pdo->exec('ALTER TABLE displays ADD COLUMN trusted INTEGER NOT NULL DEFAULT 0');
        }
        $pdo->exec('PRAGMA user_version = 16');
    }
}

/* ---- two-step login (TOTP, RFC 6238: works with Google/Microsoft Authenticator, Authy, 1Password…) ---- */
function b32_encode(string $bin): string
{
    $al = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($bin) as $ch) {
        $bits .= str_pad(decbin(ord($ch)), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        $out .= $al[bindec(str_pad($chunk, 5, '0'))];
    }
    return $out;
}

function b32_decode(string $s): string
{
    $al = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split(strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $s))) as $ch) {
        $bits .= str_pad(decbin(strpos($al, $ch)), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $out .= chr(bindec($byte));
        }
    }
    return $out;
}

function totp_code(string $secretB32, int $step): string
{
    $h = hash_hmac('sha1', pack('N2', 0, $step), b32_decode($secretB32), true);
    $o = ord($h[19]) & 15;
    $n = ((ord($h[$o]) & 0x7f) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
    return str_pad((string)($n % 1000000), 6, '0', STR_PAD_LEFT);
}

/** Returns the matching time-step (so it can't be reused) or 0. Allows ±1 step of clock drift. */
function totp_verify(string $secretB32, string $code, int $lastStep = 0): int
{
    $code = preg_replace('/\D/', '', $code);
    if (strlen($code) !== 6 || $secretB32 === '') {
        return 0;
    }
    $now = intdiv(time(), 30);
    for ($s = $now - 1; $s <= $now + 1; $s++) {
        if ($s > $lastStep && hash_equals(totp_code($secretB32, $s), $code)) {
            return $s;
        }
    }
    return 0;
}

function new_recovery_codes(): array
{
    $plain = [];
    for ($i = 0; $i < 8; $i++) {
        $plain[] = strtolower(bin2hex(random_bytes(2)) . '-' . bin2hex(random_bytes(2)));
    }
    return $plain;
}

function admin_role(): string
{
    return ($_SESSION['admin_role'] ?? 'admin') === 'moderator' ? 'moderator' : 'admin';
}

function is_full_admin(): bool
{
    return admin_role() === 'admin';
}

function install_schema(): void
{
    $pdo = db();
    $pdo->exec("
    CREATE TABLE IF NOT EXISTS displays (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        status TEXT NOT NULL DEFAULT 'pending',
        name TEXT NOT NULL,
        address TEXT NOT NULL DEFAULT '',
        city TEXT NOT NULL DEFAULT '',
        state TEXT NOT NULL DEFAULT '',
        zip TEXT NOT NULL DEFAULT '',
        lat REAL, lng REAL,
        description TEXT NOT NULL DEFAULT '',
        hours TEXT NOT NULL DEFAULT '',
        season_start TEXT NOT NULL DEFAULT '',
        season_end TEXT NOT NULL DEFAULT '',
        halloween INTEGER NOT NULL DEFAULT 0,
        halloween_notes TEXT NOT NULL DEFAULT '',
        other_holidays TEXT NOT NULL DEFAULT '',
        music_station TEXT NOT NULL DEFAULT '',
        admission TEXT NOT NULL DEFAULT '',
        donation_url TEXT NOT NULL DEFAULT '',
        parking TEXT NOT NULL DEFAULT '',
        accessible INTEGER NOT NULL DEFAULT 0,
        logo TEXT NOT NULL DEFAULT '',
        photo TEXT NOT NULL DEFAULT '',
        website TEXT NOT NULL DEFAULT '',
        facebook TEXT NOT NULL DEFAULT '',
        instagram TEXT NOT NULL DEFAULT '',
        tiktok TEXT NOT NULL DEFAULT '',
        youtube TEXT NOT NULL DEFAULT '',
        x_url TEXT NOT NULL DEFAULT '',
        other_url TEXT NOT NULL DEFAULT '',
        contact_name TEXT NOT NULL DEFAULT '',
        contact_email TEXT NOT NULL DEFAULT '',
        featured INTEGER NOT NULL DEFAULT 0,
        admin_notes TEXT NOT NULL DEFAULT '',
        reject_reason TEXT NOT NULL DEFAULT '',
        source TEXT NOT NULL DEFAULT 'public',
        ip_hash TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL,
        approved_at TEXT,
        edit_token_hash TEXT NOT NULL DEFAULT '',
        edit_token_at TEXT NOT NULL DEFAULT ''
    );
    CREATE INDEX IF NOT EXISTS idx_displays_status ON displays(status);
    CREATE TABLE IF NOT EXISTS categories (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        slug TEXT NOT NULL UNIQUE,
        label TEXT NOT NULL,
        emoji TEXT NOT NULL DEFAULT '🎄',
        color TEXT NOT NULL DEFAULT '#ffd166',
        sort INTEGER NOT NULL DEFAULT 0
    );
    CREATE TABLE IF NOT EXISTS display_categories (
        display_id INTEGER NOT NULL REFERENCES displays(id) ON DELETE CASCADE,
        category_id INTEGER NOT NULL REFERENCES categories(id) ON DELETE CASCADE,
        PRIMARY KEY (display_id, category_id)
    );
    CREATE TABLE IF NOT EXISTS sponsors (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        text TEXT NOT NULL DEFAULT '',
        url TEXT NOT NULL DEFAULT '',
        logo TEXT NOT NULL DEFAULT '',
        sort INTEGER NOT NULL DEFAULT 0,
        active INTEGER NOT NULL DEFAULT 1
    );
    CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT NOT NULL DEFAULT '');
    CREATE TABLE IF NOT EXISTS admins (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        username TEXT NOT NULL UNIQUE,
        pass_hash TEXT NOT NULL,
        created_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS rate_limits (k TEXT PRIMARY KEY, hits INTEGER NOT NULL, start INTEGER NOT NULL);
    ");
}

function seed_defaults(): void
{
    if ((int)val('SELECT COUNT(*) FROM categories') === 0) {
        $cats = [
            ['static',      'Classic Static Lights',        '💡', '#ffd166'],
            ['music',       'Animated & Synced to Music',   '🎶', '#ff4d6d'],
            ['inflatables', 'Inflatables',                  '🎅', '#4cc9f0'],
            ['projection',  'Projections & Lasers',         '✨', '#b388ff'],
            ['walkthrough', 'Walk-Through Experience',      '🚶', '#2ecc71'],
            ['nativity',    'Nativity & Religious',         '⭐', '#f4a261'],
            ['yardart',     'Yard Art & Figures',           '🦌', '#ff8fab'],
            ['mega',        'Mega / Over-the-Top Display',  '🎄', '#06d6a0'],
            ['vintage',     'Vintage & Nostalgic',          '🔔', '#c9a66b'],
            ['other',       'Something Unique',             '🎁', '#9aa5b1'],
        ];
        $st = db()->prepare('INSERT INTO categories (slug,label,emoji,color,sort) VALUES (?,?,?,?,?)');
        foreach ($cats as $i => $c) {
            $st->execute([$c[0], $c[1], $c[2], $c[3], $i + 1]);
        }
    }
    if ((int)val('SELECT COUNT(*) FROM sponsors') === 0) {
        q('INSERT INTO sponsors (name,text,url,logo,sort,active) VALUES (?,?,?,?,?,1)', [
            'Christmas on the Hill',
            'Bringing neighbors together with the magic of the holidays.',
            '', '', 1,
        ]);
    }
}

/* ------------------------------------------------------------------ */
/* Settings                                                            */
/* ------------------------------------------------------------------ */

const DEFAULT_SETTINGS = [
    'site_title'        => 'Map of Lights',
    'tagline'           => 'Find every dazzling holiday display in our community',
    'about_text'        => 'Grab the family, a cup of cocoa, and go see the lights! Tap a pin to see what each display offers, then add your favorites to My Tour to plan the perfect night out. Please be respectful of neighbors: stay in your vehicle unless a display invites you to walk through, keep the noise down, and never trample the yard.',
    'announcement'      => '',
    'map_lat'           => '39.8283',
    'map_lng'           => '-98.5795',
    'map_zoom'          => '4',
    'allow_submissions' => '1',
    'submission_notice' => 'Every submission is reviewed by a real person before it appears on the map.',
    'notify_email'      => '',
    'mail_from'         => '',
    'reply_to_email'    => '',
    'email_submitters'  => '1',
    'turnstile_site'    => '',
    'turnstile_secret'  => '',
    'sponsor_heading'   => 'Proudly sponsored by',
    'snow_default'      => '1',
    'footer_text'       => '',
    'analytics_on'      => '1',
    'geo_on'            => '1',
    'auto_backup'       => '1',
    'voting_on'         => '1',
    'site_logo'         => '',    // header logo image (file name in uploads/)
    'install_fab'       => '1',   // floating "install as an app" tab on the map page
    'site_logo_only'    => '0',   // hide the title text next to the logo
    'site_icon'         => '',    // JSON of generated icon file names
    'maintenance_on'    => '0',
    'fb_on'             => '0',   // post to the Facebook Page when a display is approved
    'fb_page_id'        => '',
    'fb_token'          => '',    // Page access token (never shown again after saving)
    'fb_version'        => 'v25.0',
    'fb_template'       => "🎄 New on the {site}: {name} in {city}!\n\n{description}\n\nSee it on the map 👇",
    'update_repo'       => 'baelinc/map_of_lights',
    'update_branch'     => 'main',
    'update_token'      => '',
    'update_cache'      => '{}',
    'installed_sha'     => '',
    'installed_at'      => '',
    'area_on'           => '0',   // only accept displays inside the drawn area
    'area_name'         => '',
    'area_poly'         => '[]',  // JSON [[lat,lng],...]
    'area_counties'     => '[]',  // JSON list of 5-digit county/parish FIPS codes
    'area_action'       => 'block', // block | flag
    'area_notice_on'    => '0',   // show the notice at the top of the add-a-display form
    'area_message'      => '',
    'maintenance_msg'   => '',
    'season_year'       => '',
    'season_started'    => '',
    'last_backup'       => '',
    'last_backup_ts'    => '0',
    'backup_freq'       => 'daily',
    'backup_hour'       => '2',
    'backup_dow'        => '0',
    'backup_dom'        => '1',
    'backup_keep'       => '14',
];

function settings_all(bool $refresh = false): array
{
    static $cache = null;
    if ($cache === null || $refresh) {
        $cache = DEFAULT_SETTINGS;
        foreach (rows('SELECT k,v FROM settings') as $r) {
            $cache[$r['k']] = $r['v'];
        }
    }
    return $cache;
}

function setting(string $key, string $default = ''): string
{
    $s = settings_all();
    return isset($s[$key]) ? (string)$s[$key] : $default;
}

function set_setting(string $key, string $value): void
{
    q('INSERT INTO settings (k,v) VALUES (?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v', [$key, $value]);
    settings_all(true);
}

/* ------------------------------------------------------------------ */
/* Signed form tokens (bot time-trap), shared by the public forms      */
/* ------------------------------------------------------------------ */

function make_form_token(): string
{
    $ts = (string)time();
    return $ts . '.' . hash_hmac('sha256', $ts . '|' . ip_hash(), secret());
}

/** Returns 'ok', 'fast', 'expired' or 'invalid'. */
function check_form_token(string $t): string
{
    if (!preg_match('/^(\d{9,12})\.([a-f0-9]{64})$/', $t, $m)) {
        return 'invalid';
    }
    if (!hash_equals(hash_hmac('sha256', $m[1] . '|' . ip_hash(), secret()), $m[2])) {
        return 'invalid';
    }
    $age = time() - (int)$m[1];
    return $age < 6 ? 'fast' : ($age > 4 * 3600 ? 'expired' : 'ok');
}

/* ------------------------------------------------------------------ */
/* Rate limiting + client identity                                     */
/* ------------------------------------------------------------------ */

function client_ip(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

function ip_hash(): string
{
    return substr(hash_hmac('sha256', client_ip(), secret()), 0, 24);
}

/** Records a hit; returns false when the limit has been exceeded. */
function rate_limit(string $key, int $max, int $windowSeconds): bool
{
    $key = substr($key, 0, 120);
    $t = time();
    if (random_int(1, 50) === 1) {
        q('DELETE FROM rate_limits WHERE start < ?', [$t - 172800]);
    }
    $r = row('SELECT hits,start FROM rate_limits WHERE k=?', [$key]);
    if (!$r || $r['start'] < $t - $windowSeconds) {
        q('INSERT INTO rate_limits (k,hits,start) VALUES (?,1,?) ON CONFLICT(k) DO UPDATE SET hits=1,start=excluded.start', [$key, $t]);
        return true;
    }
    if ($r['hits'] >= $max) {
        return false;
    }
    q('UPDATE rate_limits SET hits=hits+1 WHERE k=?', [$key]);
    return true;
}

function rate_peek(string $key, int $max, int $windowSeconds): bool
{
    $r = row('SELECT hits,start FROM rate_limits WHERE k=?', [substr($key, 0, 120)]);
    return !($r && $r['start'] >= time() - $windowSeconds && $r['hits'] >= $max);
}

/* ------------------------------------------------------------------ */
/* Input cleaning                                                      */
/* ------------------------------------------------------------------ */

function clean_text($v, int $max, bool $multiline = false): string
{
    $v = is_scalar($v) ? (string)$v : '';
    $v = str_replace("\r\n", "\n", $v);
    $v = preg_replace($multiline ? '/[^\P{C}\n]/u' : '/[^\P{C}]/u', ' ', $v) ?? '';
    if ($multiline) {
        $v = preg_replace("/\n{3,}/", "\n\n", $v) ?? $v;
    } else {
        $v = preg_replace('/\s+/u', ' ', $v) ?? $v;
    }
    return mb_substr(trim($v), 0, $max);
}

/** 'YYYY-MM-DDTHH:MM' (from a datetime-local box) -> 'YYYY-MM-DD HH:MM', or '' when blank/invalid. */
function clean_datetime($v): string
{
    $v = is_scalar($v) ? trim((string)$v) : '';
    if (!preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}):(\d{2})$/', $v, $m) || clean_date($m[1]) === '' || (int)$m[2] > 23 || (int)$m[3] > 59) {
        return '';
    }
    return $m[1] . ' ' . $m[2] . ':' . $m[3];
}

function notice_status(array $n): string
{
    $now = date('Y-m-d H:i');
    if (!(int)$n['active']) {
        return 'off';
    }
    if ($n['start_at'] !== '' && $now < $n['start_at']) {
        return 'scheduled';
    }
    if ($n['end_at'] !== '' && $now > $n['end_at']) {
        return 'expired';
    }
    return 'live';
}

function clean_date($v): string
{
    $v = is_scalar($v) ? trim((string)$v) : '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
        return '';
    }
    [$y, $m, $d] = array_map('intval', explode('-', $v));
    return checkdate($m, $d, $y) ? $v : '';
}

/** Returns a safe http(s) URL, '' for empty input, or false when invalid. */
function clean_url($v)
{
    $v = is_scalar($v) ? trim((string)$v) : '';
    if ($v === '') {
        return '';
    }
    if (!preg_match('~^https?://~i', $v)) {
        $v = 'https://' . $v;
    }
    if (strlen($v) > 255 || preg_match('/\s/', $v) || !filter_var($v, FILTER_VALIDATE_URL)) {
        return false;
    }
    $p = parse_url($v);
    if (!$p || empty($p['host']) || strpos($p['host'], '.') === false || isset($p['user']) || isset($p['pass'])) {
        return false;
    }
    return $v;
}

/** Accepts a profile URL or a plain @handle for the given platform. */
function clean_social(string $platform, $v)
{
    $v = is_scalar($v) ? trim((string)$v) : '';
    if ($v === '') {
        return '';
    }
    $map = [
        'facebook'  => ['https://facebook.com/', ['facebook.com', 'fb.com', 'fb.me']],
        'instagram' => ['https://instagram.com/', ['instagram.com']],
        'tiktok'    => ['https://tiktok.com/@', ['tiktok.com']],
        'youtube'   => ['https://youtube.com/@', ['youtube.com', 'youtu.be']],
        'x'         => ['https://x.com/', ['x.com', 'twitter.com']],
    ];
    [$prefix, $hosts] = $map[$platform];
    if ($v[0] === '@' || (strpos($v, '.') === false && strpos($v, '/') === false)) {
        $h = ltrim($v, '@');
        return preg_match('/^[A-Za-z0-9._-]{2,60}$/', $h) ? $prefix . $h : false;
    }
    $u = clean_url($v);
    if ($u === false || $u === '') {
        return false;
    }
    $host = strtolower((string)parse_url($u, PHP_URL_HOST));
    $host = preg_replace('/^(www|m|mobile)\./', '', $host);
    foreach ($hosts as $h) {
        if ($host === $h) {
            return $u;
        }
    }
    return false;
}

/**
 * Validates + normalises a display submission (used by the public form and the admin).
 * Returns [data, categoryIds, errors].
 */
function clean_display(array $in): array
{
    $err = [];
    $d = [];
    $d['name'] = clean_text($in['name'] ?? '', 80);
    $d['address'] = clean_text($in['address'] ?? '', 160);
    $d['city'] = clean_text($in['city'] ?? '', 60);
    $d['state'] = clean_text($in['state'] ?? '', 30);
    $d['zip'] = clean_text($in['zip'] ?? '', 10);
    $d['description'] = clean_text($in['description'] ?? '', 1200, true);
    $d['hours'] = clean_text($in['hours'] ?? '', 160);
    $d['season_start'] = clean_date($in['season_start'] ?? '');
    $d['season_end'] = clean_date($in['season_end'] ?? '');
    $d['halloween'] = !empty($in['halloween']) ? 1 : 0;
    $d['halloween_notes'] = clean_text($in['halloween_notes'] ?? '', 200);
    $d['other_holidays'] = clean_text($in['other_holidays'] ?? '', 120);
    $d['music_station'] = clean_text($in['music_station'] ?? '', 24);
    $d['admission'] = clean_text($in['admission'] ?? '', 120);
    $d['parking'] = clean_text($in['parking'] ?? '', 160);
    $d['accessible'] = !empty($in['accessible']) ? 1 : 0;
    $d['contact_name'] = clean_text($in['contact_name'] ?? '', 80);
    $d['contact_email'] = clean_text($in['contact_email'] ?? '', 120);

    if ($d['name'] === '') {
        $err[] = 'Please enter the name of your display.';
    }
    if ($d['address'] === '') {
        $err[] = 'Please enter the street address.';
    }
    if ($d['contact_email'] !== '' && !filter_var($d['contact_email'], FILTER_VALIDATE_EMAIL)) {
        $err[] = 'That contact email address does not look right.';
    }
    if ($d['season_start'] && $d['season_end'] && $d['season_end'] < $d['season_start']) {
        $err[] = 'The "lights off" date is before the "lights on" date.';
    }

    $urls = ['website' => 'Website', 'donation_url' => 'Donation link', 'other_url' => 'Other link', 'video_url' => 'Video link',
        'remote_falcon_url' => 'Remote Falcon link', 'pulsemesh_url' => 'PulseMesh link'];
    foreach ($urls as $k => $label) {
        $u = clean_url($in[$k] ?? '');
        if ($u === false) {
            $err[] = "The $label is not a valid web address.";
            $u = '';
        }
        $d[$k] = $u;
    }
    $socials = ['facebook' => 'Facebook', 'instagram' => 'Instagram', 'tiktok' => 'TikTok', 'youtube' => 'YouTube', 'x_url' => 'X / Twitter'];
    foreach ($socials as $k => $label) {
        $u = clean_social($k === 'x_url' ? 'x' : $k, $in[$k] ?? '');
        if ($u === false) {
            $err[] = "The $label link must be a $label profile address or @handle.";
            $u = '';
        }
        $d[$k] = $u;
    }

    $lat = $in['lat'] ?? '';
    $lng = $in['lng'] ?? '';
    $d['lat'] = $d['lng'] = null;
    if ($lat !== '' && $lng !== '' && is_numeric($lat) && is_numeric($lng)
        && abs((float)$lat) <= 90 && abs((float)$lng) <= 180 && !((float)$lat == 0 && (float)$lng == 0)) {
        $d['lat'] = round((float)$lat, 6);
        $d['lng'] = round((float)$lng, 6);
    }

    $catIds = [];
    $valid = array_column(rows('SELECT id FROM categories'), 'id');
    foreach ((array)($in['categories'] ?? []) as $cid) {
        if (is_scalar($cid) && in_array((int)$cid, array_map('intval', $valid), true)) {
            $catIds[(int)$cid] = (int)$cid;
        }
    }
    return [$d, array_values($catIds), $err];
}

function set_display_categories(int $id, array $catIds): void
{
    q('DELETE FROM display_categories WHERE display_id=?', [$id]);
    $st = db()->prepare('INSERT OR IGNORE INTO display_categories (display_id,category_id) VALUES (?,?)');
    foreach ($catIds as $c) {
        $st->execute([$id, $c]);
    }
}

/* ------------------------------------------------------------------ */
/* Images                                                              */
/* ------------------------------------------------------------------ */

/**
 * Validates and re-encodes an uploaded image (strips metadata / hidden payloads).
 * Returns [filename|null, error|null]. $png keeps transparency (logos), otherwise JPEG (photos).
 */
/** True when the browser sent a body bigger than PHP's post_max_size (PHP then drops $_POST and $_FILES entirely). */
function post_too_big(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
}

function save_image(?array $f, string $prefix, int $max, bool $png): array
{
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return [null, null];
    }
    if ($f['error'] !== UPLOAD_ERR_OK) {
        return [null, in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'That image is larger than this server allows. Please choose a smaller photo.' : 'The image could not be uploaded. Please try again.'];
    }
    if ($f['size'] > 3 * 1024 * 1024) {
        return [null, 'Images must be 3 MB or smaller.'];
    }
    if (!is_uploaded_file($f['tmp_name'])) {
        return [null, 'Invalid upload.'];
    }
    @ini_set('memory_limit', '256M'); // decoding big phone photos needs headroom
    $info = @getimagesize($f['tmp_name']);
    $okTypes = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP];
    if (!$info || !in_array($info[2], $okTypes, true) || $info[0] < 20 || $info[1] < 20) {
        return [null, 'Please upload a JPG, PNG, GIF or WebP image.'];
    }
    if ($info[0] * $info[1] > 24000000) {
        return [null, 'That image has too many pixels. Please resize it first.'];
    }
    $raw = @file_get_contents($f['tmp_name']);
    $src = $raw === false ? false : @imagecreatefromstring($raw);
    if (!$src) {
        return [null, 'That image file could not be read.'];
    }
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $ex = @exif_read_data($f['tmp_name']);
        $rot = [3 => 180, 6 => -90, 8 => 90][$ex['Orientation'] ?? 0] ?? 0;
        if ($rot) {
            $r = @imagerotate($src, $rot, 0);
            if ($r) {
                $src = $r;
            }
        }
    }
    $w = imagesx($src);
    $h = imagesy($src);
    $scale = min(1, $max / max($w, $h));
    $nw = max(1, (int)round($w * $scale));
    $nh = max(1, (int)round($h * $scale));
    $dst = imagecreatetruecolor($nw, $nh);
    if ($png) {
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
    } else {
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
    }
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    $name = $prefix . '_' . bin2hex(random_bytes(10)) . ($png ? '.png' : '.jpg');
    $path = UPLOAD_DIR . '/' . $name;
    $ok = $png ? imagepng($dst, $path, 6) : imagejpeg($dst, $path, 84);
    imagedestroy($src);
    imagedestroy($dst);
    if (!$ok) {
        return [null, 'Could not save the image (is the uploads folder writable?).'];
    }
    @chmod($path, 0644);
    return [$name, null];
}

function delete_upload(?string $name): void
{
    if ($name && preg_match('/^[a-z]+_[a-f0-9]{20}\.(png|jpg)$/', $name)) {
        @unlink(UPLOAD_DIR . '/' . $name);
    }
}

function upload_url(string $name, string $prefix = ''): string
{
    return $name === '' ? '' : $prefix . 'uploads/' . rawurlencode($name);
}

/* ------------------------------------------------------------------ */
/* External helpers: geocoding, mail, Turnstile                        */
/* ------------------------------------------------------------------ */

function http_request(string $url, array $post = null, int $timeout = 6): ?string
{
    if (!function_exists('curl_init')) {
        $ctx = stream_context_create(['http' => [
            'method'  => $post !== null ? 'POST' : 'GET',
            'timeout' => $timeout,
            'header'  => "User-Agent: MapOfLights/1.0\r\n" . ($post !== null ? "Content-Type: application/x-www-form-urlencoded\r\n" : ''),
            'content' => $post !== null ? http_build_query($post) : '',
        ]]);
        $r = @file_get_contents($url, false, $ctx);
        return $r === false ? null : $r;
    }
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_USERAGENT      => 'MapOfLights/1.0 (' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . ')',
    ];
    if ($post !== null) {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = http_build_query($post);
    }
    curl_setopt_array($ch, $opts);
    $out = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ($out !== false && $code >= 200 && $code < 300) ? (string)$out : null;
}

function us_state_name(string $s): string
{
    static $m = ['AL'=>'Alabama','AK'=>'Alaska','AZ'=>'Arizona','AR'=>'Arkansas','CA'=>'California','CO'=>'Colorado','CT'=>'Connecticut','DE'=>'Delaware','FL'=>'Florida','GA'=>'Georgia','HI'=>'Hawaii','ID'=>'Idaho','IL'=>'Illinois','IN'=>'Indiana','IA'=>'Iowa','KS'=>'Kansas','KY'=>'Kentucky','LA'=>'Louisiana','ME'=>'Maine','MD'=>'Maryland','MA'=>'Massachusetts','MI'=>'Michigan','MN'=>'Minnesota','MS'=>'Mississippi','MO'=>'Missouri','MT'=>'Montana','NE'=>'Nebraska','NV'=>'Nevada','NH'=>'New Hampshire','NJ'=>'New Jersey','NM'=>'New Mexico','NY'=>'New York','NC'=>'North Carolina','ND'=>'North Dakota','OH'=>'Ohio','OK'=>'Oklahoma','OR'=>'Oregon','PA'=>'Pennsylvania','RI'=>'Rhode Island','SC'=>'South Carolina','SD'=>'South Dakota','TN'=>'Tennessee','TX'=>'Texas','UT'=>'Utah','VT'=>'Vermont','VA'=>'Virginia','WA'=>'Washington','WV'=>'West Virginia','WI'=>'Wisconsin','WY'=>'Wyoming','DC'=>'District of Columbia'];
    $k = strtoupper(trim($s));
    return $m[$k] ?? trim($s);
}

/**
 * Finds coordinates for a US address, getting less exact only when it has to:
 *   1. US Census (exact street address)   2. OpenStreetMap exact address
 *   3. OpenStreetMap the road itself       4. the ZIP code area
 * $p = ['street'=>, 'city'=>, 'state'=>, 'zip'=>]. Returns [lat, lng, label, approximate] or null.
 */
function geocode(string $full, ?array $p = null): ?array
{
    $full = trim(preg_replace('/\s+/', ' ', $full) ?? '');
    $p = $p ?? ['street' => $full, 'city' => '', 'state' => '', 'zip' => ''];
    $street = trim((string)($p['street'] ?? ''));
    $city = trim((string)($p['city'] ?? ''));
    $state = trim((string)($p['state'] ?? ''));
    $zip = preg_match('/\d{5}/', (string)($p['zip'] ?? ''), $zm) ? $zm[0] : '';
    if ($full === '' && $street === '') {
        return null;
    }
    $oneLine = trim(implode(', ', array_filter([$street, $city, trim($state . ' ' . $zip)])), ' ,') ?: $full;

    // 1) US Census, exact
    $res = http_request('https://geocoding.geo.census.gov/geocoder/locations/onelineaddress?benchmark=Public_AR_Current&format=json&address=' . rawurlencode($oneLine), null, 8);
    $j = $res ? json_decode($res, true) : null;
    $m = $j['result']['addressMatches'][0] ?? null;
    if ($m && isset($m['coordinates']['x'], $m['coordinates']['y'])) {
        return [round((float)$m['coordinates']['y'], 6), round((float)$m['coordinates']['x'], 6), (string)($m['matchedAddress'] ?? $oneLine), false];
    }

    // OpenStreetMap helper: structured query, optional local bias
    $bias = '';
    if ((int)setting('map_zoom') >= 8) {
        $la = (float)setting('map_lat');
        $ln = (float)setting('map_lng');
        $bias = '&viewbox=' . ($ln - 0.7) . ',' . ($la + 0.7) . ',' . ($ln + 0.7) . ',' . ($la - 0.7);
    }
    $osm = function (array $q, bool $useBias) use ($bias): ?array {
        $url = 'https://nominatim.openstreetmap.org/search?format=jsonv2&limit=1&countrycodes=us' . ($useBias ? $bias : '') . '&' . http_build_query($q);
        $r = http_request($url, null, 8);
        $j = $r ? json_decode($r, true) : null;
        if (is_array($j) && !empty($j[0]['lat']) && !empty($j[0]['lon'])) {
            return [round((float)$j[0]['lat'], 6), round((float)$j[0]['lon'], 6), (string)($j[0]['display_name'] ?? '')];
        }
        return null;
    };
    $struct = function (string $st) use ($city, $state, $zip): array {
        return array_filter(['street' => $st, 'city' => $city, 'state' => us_state_name($state), 'postalcode' => $zip]);
    };

    // 2) OpenStreetMap exact address
    if ($street !== '' && ($r = $osm($struct($street), false))) {
        return [$r[0], $r[1], $r[2], false];
    }
    // 3) The road itself (house number dropped): near the right place, user drags the pin
    $road = preg_replace('/^\d+[A-Za-z]?(\s+|-)/', '', $street) ?? $street;
    if ($road !== '' && ($r = $osm($struct($road), false))) {
        return [$r[0], $r[1], $r[2], true];
    }
    if ($road !== '' && ($r = $osm(['q' => trim($road . ' ' . $city . ' ' . us_state_name($state))], true))) {
        return [$r[0], $r[1], $r[2], true];
    }
    // 4) The ZIP code area / town
    if ($zip !== '' && ($r = $osm(array_filter(['postalcode' => $zip, 'state' => us_state_name($state)]), false))) {
        return [$r[0], $r[1], $r[2], true];
    }
    if ($city !== '' && ($r = $osm(array_filter(['city' => $city, 'state' => us_state_name($state)]), false))) {
        return [$r[0], $r[1], $r[2], true];
    }
    return null;
}

function send_mail(string $to, string $subject, string $body, string $replyTo = ''): bool
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $host = preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $host = preg_replace('/^www\./', '', $host);
    $from = setting('mail_from') ?: ('noreply@' . $host);
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
        $from = 'noreply@' . $host;
    }
    $title = str_replace(["\r", "\n"], '', setting('site_title'));
    $headers = 'From: =?UTF-8?B?' . base64_encode($title) . "?= <$from>\r\n"
        . "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n";
    if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
        $headers .= 'Reply-To: ' . str_replace(["\r", "\n"], '', $replyTo) . "\r\n";
    }
    $subject = '=?UTF-8?B?' . base64_encode(str_replace(["\r", "\n"], ' ', $subject)) . '?=';
    return @mail($to, $subject, $body, $headers);
}

function turnstile_enabled(): bool
{
    return setting('turnstile_site') !== '' && setting('turnstile_secret') !== '';
}

function turnstile_verify(string $response): bool
{
    if ($response === '' || strlen($response) > 2100) {
        return false;
    }
    $res = http_request('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
        'secret'   => setting('turnstile_secret'),
        'response' => $response,
        'remoteip' => client_ip(),
    ], 8);
    $j = $res ? json_decode($res, true) : null;
    return is_array($j) && !empty($j['success']);
}

/* ------------------------------------------------------------------ */
/* Admin auth                                                          */
/* ------------------------------------------------------------------ */

function admin_logged_in(): bool
{
    start_session();
    if (empty($_SESSION['admin_id'])) {
        return false;
    }
    $ua = hash('sha256', $_SERVER['HTTP_USER_AGENT'] ?? '');
    if (($_SESSION['ua'] ?? '') !== $ua || (time() - (int)($_SESSION['last'] ?? 0)) > 7200) {
        $_SESSION = [];
        return false;
    }
    $_SESSION['last'] = time();
    return true;
}

/** Pages a moderator may open. */
const MOD_PAGES = ['index.php', 'edit.php', 'edits.php', 'messages.php', 'message.php', 'action.php', 'security.php', 'logout.php'];

function require_admin(): void
{
    if (!installed()) {
        header('Location: ../setup.php');
        exit;
    }
    send_security_headers();
    header('Cache-Control: no-store');
    if (!admin_logged_in()) {
        header('Location: login.php');
        exit;
    }
    // role may have been changed or the account removed since login
    $a = row('SELECT role FROM admins WHERE id=?', [(int)$_SESSION['admin_id']]);
    if (!$a) {
        $_SESSION = [];
        header('Location: login.php');
        exit;
    }
    $_SESSION['admin_role'] = $a['role'];
    if ($a['role'] === 'moderator' && !in_array(basename($_SERVER['SCRIPT_NAME']), MOD_PAGES, true)) {
        header('Location: index.php');
        exit;
    }
}

function flash(?string $msg = null, string $type = 'ok')
{
    start_session();
    if ($msg !== null) {
        $_SESSION['flash'] = [$msg, $type];
        return null;
    }
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

/** Fields an owner may change through their private edit link (all changes need admin approval). */
const EDIT_FIELDS = [
    'name' => 'Name', 'description' => 'Description', 'address' => 'Street address', 'city' => 'City', 'state' => 'State', 'zip' => 'ZIP',
    'hours' => 'Nightly hours', 'season_start' => 'Lights on', 'season_end' => 'Lights off', 'halloween' => 'Also does Halloween',
    'halloween_notes' => 'Halloween notes', 'other_holidays' => 'Other holidays', 'music_station' => 'Radio station',
    'admission' => 'Admission', 'donation_url' => 'Donation link', 'parking' => 'Parking tips', 'accessible' => 'Accessible',
    'website' => 'Website', 'facebook' => 'Facebook', 'instagram' => 'Instagram', 'tiktok' => 'TikTok', 'youtube' => 'YouTube',
    'x_url' => 'X / Twitter', 'other_url' => 'Other link', 'video_url' => 'Show video link', 'remote_falcon_url' => 'Remote Falcon link', 'pulsemesh_url' => 'PulseMesh link', 'contact_name' => 'Contact name', 'contact_email' => 'Contact email',
    'lat' => 'Map latitude', 'lng' => 'Map longitude',
];


/** Makes a fresh private edit link for a display; any older link stops working. Only the hash is stored. */
function new_edit_link_url(int $id): string
{
    $token = bin2hex(random_bytes(20));
    q('UPDATE displays SET edit_token_hash=?, edit_token_enc=?, edit_token_at=? WHERE id=?', [hash('sha256', $token), token_encrypt($token), now(), $id]);
    return base_url() . '/edit.php?t=' . $token;
}

/** The link currently in force, or null if there is none or it was created before links could be viewed. */
function current_edit_link_url(int $id): ?string
{
    $r = row('SELECT edit_token_hash, edit_token_enc FROM displays WHERE id=?', [$id]);
    if (!$r || $r['edit_token_hash'] === '' || $r['edit_token_enc'] === '') {
        return null;
    }
    $t = token_decrypt($r['edit_token_enc']);
    if ($t === null || !hash_equals($r['edit_token_hash'], hash('sha256', $t))) {
        return null;
    }
    return base_url() . '/edit.php?t=' . $t;
}

/** Keep the existing link when there is one (and $regen is false); otherwise make a new one. */
function edit_link_url(int $id, bool $regen): string
{
    if (!$regen && ($u = current_edit_link_url($id)) !== null) {
        return $u;
    }
    return new_edit_link_url($id);
}

function token_key(): string
{
    return hash('sha256', 'edit-link|' . secret(), true);
}

function token_encrypt(string $plain): string
{
    if (!function_exists('openssl_encrypt')) {
        return '';
    }
    $iv = random_bytes(12);
    $tag = '';
    $c = openssl_encrypt($plain, 'aes-256-gcm', token_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return $c === false ? '' : base64_encode($iv . $tag . $c);
}

function token_decrypt(string $blob): ?string
{
    $raw = base64_decode($blob, true);
    if ($raw === false || strlen($raw) < 29 || !function_exists('openssl_decrypt')) {
        return null;
    }
    $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', token_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $p === false ? null : $p;
}


/**
 * Approximate location of the current visitor: [country, region/state, city, county/parish].
 * Uses a one-way IP hash as the cache key, so the IP address itself is never stored.
 * The IP is sent to ipwho.is (free, no account) only the first time that address is seen.
 */
function visitor_geo(): array
{
    $none = ['', '', '', ''];
    $key = ip_hash();
    $c = row('SELECT country,region,city,county FROM geo_cache WHERE ip_hash=? AND ts>?', [$key, time() - 30 * 86400]);
    if ($c) {
        return [$c['country'], $c['region'], $c['city'], $c['county']];
    }
    $ip = client_ip();
    if (setting('geo_on', '1') !== '1' || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return $none;
    }
    if (!rate_limit('geo:lookups', 250, 3600)) { // stay well inside the free service's limits
        return $none;
    }
    $raw = http_request('https://ipwho.is/' . rawurlencode($ip) . '?fields=success,country,country_code,region,city,latitude,longitude', null, 3);
    $j = $raw ? json_decode($raw, true) : null;
    if (!is_array($j) || empty($j['success'])) {
        return $none;
    }
    $country = substr((string)($j['country'] ?? ''), 0, 60);
    $region = substr((string)($j['region'] ?? ''), 0, 60);
    $city = substr((string)($j['city'] ?? ''), 0, 60);
    $county = '';
    if (($j['country_code'] ?? '') === 'US' && $city !== '' && isset($j['latitude'], $j['longitude'])) {
        $ck = strtolower($city . '|' . $region);
        $cc = row('SELECT county FROM county_cache WHERE k=?', [$ck]);
        if ($cc) {
            $county = $cc['county'];
        } else {
            $r = http_request('https://geo.fcc.gov/api/census/area?format=json&lat=' . round((float)$j['latitude'], 3) . '&lon=' . round((float)$j['longitude'], 3), null, 3);
            $fj = $r ? json_decode($r, true) : null;
            $county = (string)($fj['results'][0]['county_name'] ?? '');
            if ($county !== '') {
                q('INSERT OR REPLACE INTO county_cache (k,county,ts) VALUES (?,?,?)', [$ck, substr($county, 0, 60), time()]);
            }
        }
    }
    q('INSERT OR REPLACE INTO geo_cache (ip_hash,country,region,city,county,ts) VALUES (?,?,?,?,?,?)', [$key, $country, $region, $city, $county, time()]);
    if (random_int(1, 100) === 1) {
        q('DELETE FROM geo_cache WHERE ts<?', [time() - 30 * 86400]);
    }
    return [$country, $region, $city, $county];
}


/* ------------------------------------------------------------------ */
/* Backups                                                             */
/* ------------------------------------------------------------------ */

function backup_dir(): string
{
    $d = DATA_DIR . '/backups';
    if (!is_dir($d)) {
        @mkdir($d, 0750, true);
    }
    if (!is_file($d . '/.htaccess')) {
        @file_put_contents($d . '/.htaccess', "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
        @file_put_contents($d . '/index.html', '');
    }
    return $d;
}

/** Zips a consistent copy of the database, the private config and every uploaded image. Returns the file name or ''. */
function make_backup(): string
{
    if (!class_exists('ZipArchive')) {
        return '';
    }
    @set_time_limit(120);
    $dir = backup_dir();
    $tmpDb = $dir . '/_tmp_' . bin2hex(random_bytes(4)) . '.sqlite';
    try {
        db()->exec("VACUUM INTO '" . str_replace("'", "''", $tmpDb) . "'");
    } catch (Throwable $e) {
        // older SQLite: fall back to a plain file copy
        @copy(DATA_DIR . '/' . (config()['db'] ?? ''), $tmpDb);
    }
    $name = 'backup-' . gmdate('Y-m-d_His') . '-' . bin2hex(random_bytes(4)) . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($dir . '/' . $name, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($tmpDb);
        return '';
    }
    if (is_file($tmpDb)) {
        $zip->addFile($tmpDb, 'database.sqlite');
    }
    if (is_file(DATA_DIR . '/config.local.php')) {
        $zip->addFile(DATA_DIR . '/config.local.php', 'config.local.php');
    }
    foreach (glob(UPLOAD_DIR . '/*') ?: [] as $f) {
        if (is_file($f) && basename($f) !== '.htaccess') {
            $zip->addFile($f, 'uploads/' . basename($f));
        }
    }
    $zip->addFromString('README.txt', "Map of Lights backup made " . gmdate('c') . " UTC.\nTo restore: put database.sqlite in your data folder under the name used in config.local.php (the 'db' value), put config.local.php back in the data folder, and copy the uploads folder contents into /uploads.\n");
    $ok = $zip->close();
    @unlink($tmpDb);
    if (!$ok) {
        return '';
    }
    set_setting('last_backup', date('Y-m-d H:i'));
    set_setting('last_backup_ts', (string)time());
    $keep = max(3, min(120, (int)setting('backup_keep', '14')));
    $all = glob($dir . '/backup-*.zip') ?: [];
    rsort($all);
    foreach (array_slice($all, $keep) as $old) {
        @unlink($old);
    }
    return $name;
}

/**
 * Restores a backup zip made by make_backup(). Returns '' on success or an error message.
 * Safety: the zip is checked first, a "before restore" backup of the current site is made, and the old
 * database is only replaced once the new one passed an integrity check.
 */
function restore_backup(string $zipPath): string
{
    if (!class_exists('ZipArchive')) {
        return 'This server has no PHP zip support.';
    }
    @set_time_limit(300);
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        return 'That file is not a valid zip.';
    }
    if ($zip->locateName('database.sqlite') === false) {
        $zip->close();
        return 'That zip is not a Map of Lights backup (no database inside).';
    }
    $dir = backup_dir();
    $tmp = $dir . '/_restore_' . bin2hex(random_bytes(4)) . '.sqlite';
    $in = $zip->getStream('database.sqlite');
    $out = $in ? fopen($tmp, 'wb') : false;
    if (!$in || !$out) {
        $zip->close();
        return 'Could not read the database from the backup.';
    }
    stream_copy_to_stream($in, $out);
    fclose($in);
    fclose($out);
    try {
        $t = new PDO('sqlite:' . $tmp, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $ok = $t->query('PRAGMA integrity_check')->fetchColumn() === 'ok';
        $tables = $t->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
        $admins = in_array('admins', $tables, true) ? (int)$t->query('SELECT COUNT(*) FROM admins')->fetchColumn() : 0;
        $t = null;
        if (!$ok || !in_array('displays', $tables, true) || $admins < 1) {
            throw new RuntimeException('bad');
        }
    } catch (Throwable $e) {
        @unlink($tmp);
        $zip->close();
        return 'The database inside that backup is damaged or incomplete, so nothing was changed.';
    }
    $safety = make_backup(); // can undo everything with this
    if ($safety === '') {
        @unlink($tmp);
        $zip->close();
        return 'Could not make a safety copy of the current site first, so nothing was changed.';
    }
    $live = DATA_DIR . '/' . (config()['db'] ?? 'lights.sqlite');
    if (!@rename($tmp, $live)) {
        if (!@copy($tmp, $live)) {
            @unlink($tmp);
            $zip->close();
            return 'Could not replace the database file (permissions?). Nothing was changed.';
        }
        @unlink($tmp);
    }
    @unlink($live . '-wal');
    @unlink($live . '-shm');
    // pictures: copy back (never deletes pictures that are not in the backup)
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $n = (string)$zip->getNameIndex($i);
        if (strpos($n, 'uploads/') !== 0 || substr($n, -1) === '/') {
            continue;
        }
        $base = basename($n);
        if ($base !== $n && substr($n, 0, 8) === 'uploads/' && strpos(substr($n, 8), '/') === false && preg_match('/^[A-Za-z0-9._-]+\.(jpe?g|png|gif|webp)$/i', $base)) {
            $s = $zip->getStream($n);
            if ($s && ($d = fopen(UPLOAD_DIR . '/' . $base, 'wb'))) {
                stream_copy_to_stream($s, $d);
                fclose($d);
                fclose($s);
            }
        }
    }
    $zip->close();
    return '';
}

/** Start of the most recent scheduled backup slot (daily / weekly on a weekday / monthly on a day), at the chosen hour. */
function backup_slot_start(?int $now = null): int
{
    $now = $now ?? time();
    $hour = max(0, min(23, (int)setting('backup_hour', '2')));
    $freq = setting('backup_freq', 'daily');
    $today = mktime($hour, 0, 0, (int)date('n', $now), (int)date('j', $now), (int)date('Y', $now));
    if ($freq === 'weekly') {
        $dow = max(0, min(6, (int)setting('backup_dow', '0'))); // 0 = Sunday
        $back = ((int)date('w', $now) - $dow + 7) % 7;
        $slot = strtotime("-$back days", $today);
    } elseif ($freq === 'monthly') {
        $dom = max(1, min(28, (int)setting('backup_dom', '1')));
        $slot = mktime($hour, 0, 0, (int)date('n', $now), $dom, (int)date('Y', $now));
        if ($slot > $now) {
            $slot = mktime($hour, 0, 0, (int)date('n', $now) - 1, $dom, (int)date('Y', $now));
        }
        return $slot;
    } else {
        $slot = $today;
    }
    return $slot > $now ? strtotime('-1 day', $slot) - ($freq === 'weekly' ? 6 * 86400 : 0) : $slot;
}

/** Runs the automatic backup when the schedule says one is due, after the page has been sent to the visitor. */
function maybe_daily_backup(): void
{
    $freq = setting('backup_freq', 'daily');
    if (setting('auto_backup', '1') !== '1' || $freq === 'off') {
        return;
    }
    $last = (int)setting('last_backup_ts', '0');
    if ($last === 0 && setting('last_backup') !== '') {
        $last = (int)strtotime(setting('last_backup')) ?: 0;
    }
    $slot = backup_slot_start();
    if ($last >= $slot) {
        return;
    }
    set_setting('last_backup_ts', (string)time()); // claim this slot first so parallel visitors don't all run it
    register_shutdown_function(function () {
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        try {
            make_backup();
        } catch (Throwable $e) {
            // never bother visitors with backup problems
        }
    });
}


/** Settings-driven "season" for yearly renewals. */
function season_year(): int
{
    $y = (int)setting('season_year');
    return $y > 2000 ? $y : (int)gmdate('Y');
}

function renewal_active(): bool
{
    return setting('season_started') !== '';
}

/** Marks a display as decorating this season; brings it back onto the map if a renewal clean-up hid it. */
function confirm_season(int $id): void
{
    q('UPDATE displays SET season_confirmed=?, updated_at=? WHERE id=?', [season_year(), now(), $id]);
    q('UPDATE displays SET status="approved", hidden_by_renewal=0 WHERE id=? AND status="hidden" AND hidden_by_renewal=1', [$id]);
}


/* ------------------------------------------------------------------ */
/* Extra photos ("gallery"), up to GALLERY_MAX per display             */
/* ------------------------------------------------------------------ */

const GALLERY_MAX = 3;

/** Safe list of file names from a JSON column or array. */
function gallery_list($v): array
{
    $a = is_array($v) ? $v : (json_decode((string)$v, true) ?: []);
    return array_values(array_filter(array_map('strval', $a), fn($f) => (bool)preg_match('/^[A-Za-z0-9_.\-]{5,80}$/', $f)));
}

/**
 * Saves the files chosen in <input type="file" name="gallery[]" multiple>, at most $slots of them.
 * Returns [list of saved file names, list of error messages].
 */
function save_gallery_uploads(?array $f, int $slots): array
{
    $saved = [];
    $errors = [];
    if (!$f || !isset($f['name']) || !is_array($f['name'])) {
        return [[], []];
    }
    $n = count($f['name']);
    for ($i = 0; $i < $n; $i++) {
        if (($f['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if (count($saved) >= $slots) {
            $errors[] = 'You can have up to ' . GALLERY_MAX . ' extra photos, so some were not added. Remove one first to make room.';
            break;
        }
        $one = ['name' => $f['name'][$i], 'type' => $f['type'][$i] ?? '', 'tmp_name' => $f['tmp_name'][$i] ?? '', 'error' => $f['error'][$i], 'size' => $f['size'][$i] ?? 0];
        [$file, $err] = save_image($one, 'photo', 1400, false);
        if ($err) {
            $errors[] = $err;
        } elseif ($file) {
            $saved[] = $file;
        }
    }
    return [$saved, $errors];
}

function delete_gallery_files(array $files): void
{
    foreach ($files as $f) {
        delete_upload((string)$f);
    }
}


/* ------------------------------------------------------------------ */
/* Maintenance mode: visitors see a "back soon" page; logged-in admins and the admin area keep working */
/* ------------------------------------------------------------------ */
function maintenance_gate(): void
{
    if (PHP_SAPI === 'cli' || !installed()) {
        return;
    }
    $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    if (strpos($script, '/admin/') !== false || basename($script) === 'setup.php' || setting('maintenance_on') !== '1') {
        return;
    }
    start_session();
    if (!empty($_SESSION['admin_id'])) {
        return; // admins can still see and test the live site
    }
    $msg = setting('maintenance_msg') ?: 'We are making some improvements and will be back shortly.';
    http_response_code(503);
    header('Retry-After: 3600');
    header('Cache-Control: no-store');
    $wantsJson = in_array(basename($script), ['api.php', 'vote.php', 'track.php', 'geocode.php'], true);
    if ($wantsJson) {
        header('Content-Type: application/json');
        echo json_encode(['error' => 'maintenance', 'message' => $msg]);
        exit;
    }
    if (in_array(basename($script), ['submit.php', 'captcha.php', 'manifest.php'], true)) {
        exit;
    }
    header('Content-Type: text/html; charset=utf-8');
    $t = e(setting('site_title'));
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . $t . ' · Back soon</title></head>'
        . '<body style="margin:0;font-family:system-ui,sans-serif;background:#0a0f24;color:#fff;text-align:center;padding:16vh 24px">'
        . '<div style="font-size:72px">🎄</div><h1>' . $t . '</h1><h2 style="font-weight:600">Be right back!</h2>'
        . '<p style="max-width:34em;margin:12px auto;font-size:1.1rem;line-height:1.5">' . nl2br(e($msg)) . '</p></body></html>';
    exit;
}
if (PHP_SAPI !== 'cli') {
    maintenance_gate();
}


/* ------------------------------------------------------------------ */
/* Service area: only accept displays inside a polygon the admin draws */
/* ------------------------------------------------------------------ */
const AREA_DEFAULT_MESSAGE = 'Thank you to everyone who wants to contribute to our page! At this time we are only accepting displays located in {area}.';

/** The saved polygon as a clean list of [lat, lng] pairs (empty when none is drawn). */
function area_poly(): array
{
    $j = json_decode(setting('area_poly', '[]'), true);
    $out = [];
    foreach (is_array($j) ? $j : [] as $p) {
        if (is_array($p) && count($p) >= 2 && is_numeric($p[0]) && is_numeric($p[1])
            && abs((float)$p[0]) <= 90 && abs((float)$p[1]) <= 180) {
            $out[] = [round((float)$p[0], 5), round((float)$p[1], 5)];
        }
    }
    return count($out) >= 3 ? array_slice($out, 0, 300) : [];
}

/** Counties/parishes the admin ticked, as 5-digit FIPS codes. */
function area_counties(): array
{
    $j = json_decode(setting('area_counties', '[]'), true);
    $out = [];
    foreach (is_array($j) ? $j : [] as $f) {
        if (is_string($f) && preg_match('/^\d{5}$/', $f)) {
            $out[$f] = $f;
        }
    }
    return array_slice(array_values($out), 0, 400);
}

/** True when displays are being checked against the drawn shape and/or the chosen counties. */
function area_enforced(): bool
{
    return setting('area_on') === '1' && (area_poly() !== [] || area_counties() !== []);
}

/** All states with their counties: [{f: '22', a: 'LA', n: 'Louisiana', c: [['22003','Allen'],...]}, ...] */
function county_index(): array
{
    static $idx = null;
    if ($idx === null) {
        $j = json_decode((string)@file_get_contents(__DIR__ . '/counties/index.json'), true);
        $idx = is_array($j) ? $j : [];
    }
    return $idx;
}

/** "Calcasieu Parish, LA" for a FIPS code ('' if unknown). */
function county_label(string $fips): string
{
    foreach (county_index() as $s) {
        if ($s['f'] === substr($fips, 0, 2)) {
            foreach ($s['c'] as $c) {
                if ($c[0] === $fips) {
                    $word = $s['a'] === 'LA' ? ' Parish' : ($s['a'] === 'AK' || $s['a'] === 'PR' || $s['a'] === 'DC' ? '' : ' County');
                    return $c[1] . $word . ', ' . $s['a'];
                }
            }
        }
    }
    return '';
}

/** A readable name for the chosen counties, e.g. "Allen, Beauregard and Calcasieu Parishes, Louisiana". */
function counties_auto_name(array $fipsList): string
{
    $by = [];
    foreach (county_index() as $s) {
        foreach ($s['c'] as $c) {
            if (in_array($c[0], $fipsList, true)) {
                $by[$s['n']]['names'][] = $c[1];
                $by[$s['n']]['la'] = $s['a'] === 'LA';
            }
        }
    }
    if (!$by || count($fipsList) > 12) {
        return count($fipsList) > 0 ? 'the selected counties' : '';
    }
    $parts = [];
    foreach ($by as $state => $x) {
        $n = $x['names'];
        $word = ($x['la'] ? 'Parish' : 'County');
        $word = count($n) > 1 ? ($x['la'] ? 'Parishes' : 'Counties') : $word;
        $last = array_pop($n);
        $parts[] = ($n ? implode(', ', $n) . ' and ' : '') . $last . ' ' . $word . ', ' . $state;
    }
    return implode('; ', $parts);
}

/** Which county a point is in, using the free FCC lookup (cached). Returns ['fips','name'] or null. */
function county_of_point(float $lat, float $lng): ?array
{
    $key = 'pt:' . round($lat, 4) . ',' . round($lng, 4);
    $c = row('SELECT county FROM county_cache WHERE k=?', [$key]);
    if ($c && strpos($c['county'], '|') !== false) {
        [$f, $n] = explode('|', $c['county'], 2);
        return ['fips' => $f, 'name' => $n];
    }
    $base = getenv('MOL_FCC_URL') ?: 'https://geo.fcc.gov/api/census/area';
    $r = http_request($base . '?format=json&lat=' . round($lat, 6) . '&lon=' . round($lng, 6), null, 6);
    $j = $r ? json_decode($r, true) : null;
    $f = (string)($j['results'][0]['county_fips'] ?? '');
    if (!preg_match('/^\d{5}$/', $f)) {
        return null;
    }
    $n = (string)($j['results'][0]['county_name'] ?? '');
    q('INSERT OR REPLACE INTO county_cache (k,county,ts) VALUES (?,?,?)', [$key, $f . '|' . substr($n, 0, 60), time()]);
    return ['fips' => $f, 'name' => $n];
}

/**
 * Offline county check using includes/counties/shapes. true = inside one of the listed counties,
 * false = outside all of them, null = outline data missing. (Outlines are simplified, so spots within
 * a few hundred metres of a county line can go either way.)
 */
function point_in_counties_local(float $lat, float $lng, array $fips): ?bool
{
    $byState = [];
    foreach ($fips as $f) {
        if (preg_match('/^(\d{2})\d{3}$/', (string)$f, $m)) {
            $byState[$m[1]][] = (string)$f;
        }
    }
    $found = false;
    foreach ($byState as $st => $list) {
        $file = __DIR__ . '/counties/shapes/' . $st . '.json';
        $d = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        if (!is_array($d)) {
            continue;
        }
        $found = true;
        foreach ($list as $f) {
            foreach ($d[$f] ?? [] as $polygon) {
                if (!$polygon || !point_in_poly($lat, $lng, $polygon[0])) {
                    continue;
                }
                $hole = false;
                foreach (array_slice($polygon, 1) as $ring) {
                    if (point_in_poly($lat, $lng, $ring)) {
                        $hole = true;
                        break;
                    }
                }
                if (!$hole) {
                    return true;
                }
            }
        }
    }
    return $found ? false : null;
}

/** Is a point inside the area? Returns [status, county|null]; status is inside | outside | unknown. */
function area_point_status(float $lat, float $lng, ?array $poly = null, ?array $counties = null): array
{
    $poly = $poly ?? area_poly();
    $counties = $counties ?? area_counties();
    $inPoly = $poly && point_in_poly($lat, $lng, $poly);
    $county = null;
    if ($counties) {
        $county = county_of_point($lat, $lng);
        if ($county && in_array($county['fips'], $counties, true)) {
            return ['inside', $county];
        }
    }
    if ($inPoly) {
        return ['inside', $county];
    }
    if ($counties && !$county) {
        // the lookup service could not be reached: use the county outlines that ship with the program
        $local = point_in_counties_local($lat, $lng, $counties);
        if ($local === true) {
            return ['inside', null];
        }
        if ($local === false) {
            return ['outside', null];
        }
        return ['unknown', null]; // no way to tell which county this is
    }
    return ['outside', $county];
}

/** The notice text (admin can edit it; {area} becomes the area name). */
function area_message(): string
{
    $m = trim(setting('area_message'));
    $m = $m !== '' ? $m : AREA_DEFAULT_MESSAGE;
    $name = trim(setting('area_name'));
    if ($name === '') {
        $name = counties_auto_name(area_counties());
    }
    return str_replace('{area}', $name !== '' ? $name : 'our service area', $m);
}

/** Ray-casting point-in-polygon test. */
function point_in_poly(float $lat, float $lng, array $poly): bool
{
    $in = false;
    $n = count($poly);
    for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
        [$yi, $xi] = $poly[$i];
        [$yj, $xj] = $poly[$j];
        if ((($yi > $lat) !== ($yj > $lat)) && ($lng < ($xj - $xi) * ($lat - $yi) / (($yj - $yi) ?: 1e-12) + $xi)) {
            $in = !$in;
        }
    }
    return $in;
}

/**
 * Decides where an address really is (we look it up ourselves; a pin the visitor dragged is not trusted
 * when the address can be found). Returns [inside|outside|unknown, lat|null, lng|null, county label].
 */
function area_check(array $d, ?array $poly = null, ?array $counties = null): array
{
    $poly = $poly ?? area_poly();
    $counties = $counties ?? area_counties();
    if (!$poly && !$counties) {
        return ['inside', null, null, ''];
    }
    $g = geocode('', ['street' => $d['address'] ?? '', 'city' => $d['city'] ?? '', 'state' => $d['state'] ?? '', 'zip' => $d['zip'] ?? '']);
    if ($g) {
        $lat = (float)$g[0];
        $lng = (float)$g[1];
    } elseif (isset($d['lat'], $d['lng']) && $d['lat'] !== null && $d['lat'] !== '') {
        $lat = (float)$d['lat'];
        $lng = (float)$d['lng'];
    } else {
        return ['unknown', null, null, ''];
    }
    [$st, $county] = area_point_status($lat, $lng, $poly, $counties);
    return [$st, $lat, $lng, $county ? county_label($county['fips']) ?: $county['name'] : ''];
}


/* ------------------------------------------------------------------ */
/* Site branding: header logo + app/browser icon                       */
/* ------------------------------------------------------------------ */

/** Generated icon files (i64, i180, i192, i512, m512) or null when no custom icon is set. */
function site_icon(): ?array
{
    $j = json_decode(setting('site_icon'), true);
    if (!is_array($j) || empty($j['i192']) || empty($j['i512'])) {
        return null;
    }
    foreach ($j as $k => $v) {
        if (!is_string($v) || !preg_match('/^siteicon_[a-f0-9]{20}\.png$/', $v)) {
            return null;
        }
    }
    return $j;
}

function delete_site_icon(): void
{
    foreach (site_icon() ?? [] as $f) {
        delete_upload($f);
    }
    set_setting('site_icon', '');
}

/** Turns one uploaded picture (already cleaned by save_image) into every icon size we need. Returns the file list or null. */
function make_icon_variants(string $srcName): ?array
{
    $path = UPLOAD_DIR . '/' . $srcName;
    $src = is_file($path) ? @imagecreatefrompng($path) : false;
    if (!$src) {
        return null;
    }
    $w = imagesx($src);
    $h = imagesy($src);
    $make = function (int $size, bool $opaque, float $fill) use ($src, $w, $h): ?string {
        $c = imagecreatetruecolor($size, $size);
        imagealphablending($c, false);
        imagesavealpha($c, true);
        imagefill($c, 0, 0, $opaque ? imagecolorallocate($c, 10, 15, 36) : imagecolorallocatealpha($c, 0, 0, 0, 127));
        imagealphablending($c, true);
        $s = $fill * $size / max($w, $h);
        $dw = max(1, (int)round($w * $s));
        $dh = max(1, (int)round($h * $s));
        imagecopyresampled($c, $src, (int)(($size - $dw) / 2), (int)(($size - $dh) / 2), 0, 0, $dw, $dh, $w, $h);
        $name = 'siteicon_' . bin2hex(random_bytes(10)) . '.png';
        $ok = imagepng($c, UPLOAD_DIR . '/' . $name, 6);
        imagedestroy($c);
        if ($ok) {
            @chmod(UPLOAD_DIR . '/' . $name, 0644);
        }
        return $ok ? $name : null;
    };
    $out = ['i64' => $make(64, false, 0.96), 'i180' => $make(180, true, 0.84), 'i192' => $make(192, false, 0.96),
        'i512' => $make(512, false, 0.96), 'm512' => $make(512, true, 0.62)];
    imagedestroy($src);
    if (in_array(null, $out, true)) {
        foreach ($out as $f) {
            delete_upload($f);
        }
        return null;
    }
    return $out;
}


/** "assets/app.js" -> "assets/app.js?v=<file time>" so browsers and the phone app never use an old saved copy after an update. */
function asset_v(string $rel): string
{
    $f = dirname(__DIR__) . '/' . $rel;
    return $rel . '?v=' . (is_file($f) ? filemtime($f) : 0);
}


/** Where owners' replies go: the "replies" address if set, otherwise the notification address. */
function reply_to_address(): string
{
    foreach (['reply_to_email', 'notify_email'] as $k) {
        $v = trim(setting($k));
        if ($v !== '' && filter_var($v, FILTER_VALIDATE_EMAIL)) {
            return $v;
        }
    }
    return '';
}


/* ------------------------------------------------------------------ */
/* Facebook Page posting (Graph API: POST /{page-id}/feed)             */
/* ------------------------------------------------------------------ */

function fb_ready(): bool
{
    return preg_match('/^\d{5,25}$/', setting('fb_page_id')) === 1 && strlen(setting('fb_token')) > 20;
}

/** One Graph API call. Returns [http status, decoded JSON array|null]. The token travels in the POST body, never in a URL we log. */
function fb_graph(string $method, string $path, array $params = []): array
{
    $ver = preg_match('/^v\d{1,2}\.\d$/', setting('fb_version')) ? setting('fb_version') : 'v25.0';
    $url = 'https://graph.facebook.com/' . $ver . '/' . ltrim($path, '/');
    $params['access_token'] = setting('fb_token');
    $base = getenv('MOL_FB_URL');          // tests only
    if ($base) {
        $url = rtrim($base, '/') . '/' . ltrim($path, '/');
    }
    if ($method === 'DELETE') {            // Graph API deletes take the token in the query string
        $url .= '?' . http_build_query($params);
        $params = [];
    }
    if (!function_exists('curl_init')) {
        $ctx = stream_context_create(['http' => [
            'method' => $method, 'timeout' => 10, 'ignore_errors' => true,
            'header' => "User-Agent: MapOfLights/1.0\r\nContent-Type: application/x-www-form-urlencoded\r\n",
            'content' => $method !== 'GET' ? http_build_query($params) : '',
        ]]);
        $out = @file_get_contents($method === 'GET' ? $url . '?' . http_build_query($params) : $url, false, $ctx);
        $code = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('~^HTTP/\S+\s+(\d{3})~', $h, $m)) {
                $code = (int)$m[1];
            }
        }
        return [$code, $out === false ? null : json_decode($out, true)];
    }
    $ch = curl_init($method === 'GET' ? $url . '?' . http_build_query($params) : $url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_USERAGENT => 'MapOfLights/1.0', CURLOPT_FOLLOWLOCATION => false]);
    if ($method === 'POST' || $method === 'DELETE') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
    }
    $out = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, $out === false ? null : json_decode((string)$out, true)];
}

function fb_error_text(?array $j, int $code): string
{
    $m = (string)($j['error']['message'] ?? '');
    if ($m === '') {
        return $code === 0 ? 'Could not reach Facebook from this server.' : 'Facebook answered with an error (HTTP ' . $code . ').';
    }
    return substr($m, 0, 300) . (isset($j['error']['code']) ? ' (code ' . (int)$j['error']['code'] . ')' : '');
}

/** Checks the saved Page ID + token. Returns [ok, text]. */
function fb_check(): array
{
    if (!fb_ready()) {
        return [false, 'Enter the Page ID and the Page access token first.'];
    }
    [$code, $j] = fb_graph('GET', setting('fb_page_id'), ['fields' => 'name,link']);
    if ($code === 200 && !empty($j['name'])) {
        return [true, 'Connected to the Facebook Page "' . $j['name'] . '".'];
    }
    return [false, fb_error_text($j, $code)];
}

/** The text of the post for one display (the display link is attached separately so Facebook shows its photo card). */
function fb_message(array $d): string
{
    $tpl = setting('fb_template') !== '' ? setting('fb_template') : "New on the {site}: {name} in {city}!";
    $desc = trim(preg_replace('/\s+/', ' ', (string)$d['description']) ?? '');
    if (mb_strlen($desc) > 300) {
        $desc = rtrim(mb_substr($desc, 0, 297)) . '...';
    }
    $cats = rows('SELECT c.emoji, c.label FROM categories c JOIN display_categories dc ON dc.category_id=c.id WHERE dc.display_id=? ORDER BY c.sort', [(int)$d['id']]);
    $catTxt = implode(' · ', array_map(fn($c) => trim($c['emoji'] . ' ' . $c['label']), $cats));
    $msg = strtr($tpl, ['{site}' => setting('site_title'), '{name}' => $d['name'], '{city}' => $d['city'], '{description}' => $desc,
        '{categories}' => $catTxt, '{url}' => base_url() . '/?d=' . (int)$d['id']]);
    $msg = preg_replace("/\n{3,}/", "\n\n", trim($msg)) ?? $msg;
    return mb_substr($msg, 0, 2000);
}

/** Publishes one display to the Page. Once per display unless $force. Returns [ok, text]. Never throws. */
function fb_post_display(int $id, bool $force = false): array
{
    try {
        $d = row('SELECT * FROM displays WHERE id=?', [$id]);
        if (!$d || $d['status'] !== 'approved') {
            return [false, 'Only approved displays can be posted.'];
        }
        if (!fb_ready()) {
            return [false, 'Facebook is not set up yet.'];
        }
        if (!$force && val('SELECT 1 FROM fb_posts WHERE display_id=? AND ok=1', [$id])) {
            return [true, 'Already posted to Facebook earlier.'];
        }
        [$code, $j] = fb_graph('POST', setting('fb_page_id') . '/feed', ['message' => fb_message($d), 'link' => base_url() . '/?d=' . $id]);
        if ($code === 200 && !empty($j['id'])) {
            q('INSERT INTO fb_posts (display_id,fb_post_id,ok,error,created_at) VALUES (?,?,?,?,?)', [$id, (string)$j['id'], 1, '', now()]);
            return [true, 'Posted to your Facebook Page.'];
        }
        $err = fb_error_text($j, $code);
        q('INSERT INTO fb_posts (display_id,fb_post_id,ok,error,created_at) VALUES (?,?,?,?,?)', [$id, '', 0, $err, now()]);
        return [false, $err];
    } catch (Throwable $e) {
        return [false, 'Facebook post failed: ' . substr($e->getMessage(), 0, 160)];
    }
}


/** The most recent approved display, used as the sample for previews and test posts. */
function fb_sample_display(): ?array
{
    return row('SELECT * FROM displays WHERE status="approved" ORDER BY approved_at DESC, id DESC LIMIT 1');
}

/** Publishes a clearly marked test post (does not count as a display's post). Returns [ok, text]. */
function fb_test_post(): array
{
    if (!fb_ready()) {
        return [false, 'Enter the Page ID and the Page access token first.'];
    }
    $d = fb_sample_display();
    $msg = $d ? fb_message($d) : 'New on the ' . setting('site_title') . '!';
    $link = $d ? base_url() . '/?d=' . (int)$d['id'] : base_url() . '/';
    [$code, $j] = fb_graph('POST', setting('fb_page_id') . '/feed', ['message' => "[TEST POST, safe to ignore]\n\n" . $msg, 'link' => $link]);
    if ($code === 200 && !empty($j['id'])) {
        q('INSERT INTO fb_posts (display_id,fb_post_id,ok,error,created_at) VALUES (0,?,1,"test",?)', [(string)$j['id'], now()]);
        return [true, 'Test post published on your Page. Check it, then use "Delete test post" below.'];
    }
    $err = fb_error_text($j, $code);
    q('INSERT INTO fb_posts (display_id,fb_post_id,ok,error,created_at) VALUES (0,"",0,?,?)', ['Test failed: ' . $err, now()]);
    return [false, $err];
}

/** Removes a post this site made from the Page (only ones it logged itself). */
function fb_delete_post(int $logId): array
{
    $r = row('SELECT * FROM fb_posts WHERE id=? AND ok=1 AND fb_post_id<>""', [$logId]);
    if (!$r) {
        return [false, 'That post was not found.'];
    }
    [$code, $j] = fb_graph('DELETE', $r['fb_post_id']);
    if ($code === 200 && !empty($j['success'])) {
        q('UPDATE fb_posts SET ok=2, error=? WHERE id=?', [$r['display_id'] ? 'deleted' : 'test deleted', $logId]);
        return [true, 'The post was deleted from your Page.'];
    }
    return [false, fb_error_text($j, $code)];
}


/** Applies an approved change request to the live display. */
function apply_edit(array $edit): void
{
    $pl = json_decode($edit['payload'], true) ?: [];
    $id = (int)$edit['display_id'];
    $disp = row('SELECT * FROM displays WHERE id=?', [$id]);
    if (!$disp) {
        return;
    }
    $sets = [];
    $vals = [];
    foreach (array_keys(EDIT_FIELDS) as $k) {
        if (array_key_exists($k, $pl)) {
            $sets[] = "$k=?";
            $vals[] = $pl[$k];
        }
    }
    // images
    $logo = $disp['logo'];
    $photo = $disp['photo'];
    if (!empty($pl['new_logo'])) { delete_upload($logo); $logo = $pl['new_logo']; }
    elseif (!empty($pl['remove_logo'])) { delete_upload($logo); $logo = ''; }
    if (!empty($pl['new_photo'])) { delete_upload($photo); $photo = $pl['new_photo']; }
    elseif (!empty($pl['remove_photo'])) { delete_upload($photo); $photo = ''; }
    $sets[] = 'logo=?'; $vals[] = $logo;
    $sets[] = 'photo=?'; $vals[] = $photo;
    // extra photos: keep what's there, drop the ones the owner removed, add the new ones (max GALLERY_MAX)
    $gal = gallery_list($disp['gallery']);
    $rm = gallery_list($pl['remove_gallery'] ?? []);
    $gone = array_intersect($gal, $rm);
    $gal = array_values(array_diff($gal, $rm));
    delete_gallery_files($gone);
    foreach (gallery_list($pl['new_gallery'] ?? []) as $nf) {
        if (count($gal) < GALLERY_MAX) { $gal[] = $nf; } else { delete_upload($nf); }
    }
    $sets[] = 'gallery=?'; $vals[] = json_encode($gal);
    $sets[] = 'updated_at=?'; $vals[] = now();
    $vals[] = $id;
    q('UPDATE displays SET ' . implode(',', $sets) . ' WHERE id=?', $vals);
    if (isset($pl['cats']) && is_array($pl['cats'])) {
        set_display_categories($id, array_map('intval', $pl['cats']));
    }
}

function discard_edit_images(array $edit): void
{
    $pl = json_decode($edit['payload'], true) ?: [];
    delete_upload($pl['new_logo'] ?? '');
    delete_upload($pl['new_photo'] ?? '');
    delete_gallery_files(gallery_list($pl['new_gallery'] ?? []));
}
