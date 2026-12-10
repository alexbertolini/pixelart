<?php
/**
 * Pixel Art – PHP page with a locally rendered (JavaScript) canvas.
 *
 * Run with:   php -S localhost:8000 index.php
 *
 * All drawing happens instantly in the browser. The artwork, resolution, selected
 * colour and option toggles are saved to the PHP session in the background
 * (debounced fetch() POST to ?api=save) and are restored on reload.
 *
 * Two user levels:
 *   - everyone can draw;
 *   - the "boss" (unlocked with the boss code) sees the option toggles and a Save
 *     button that stores the image's pixel code in MySQL and returns a 6-digit id.
 *
 * Settings (MySQL connection, table name, boss code) live in ww_config.php next to this
 * file. The table is created automatically on the first save.
 */
declare(strict_types=1);
session_start();

const MIN_SIZE = 4;
const MAX_SIZE = 100;
const WORK_MIN = 10000000, WORK_MAX = 99999999;   // saved-work codes have 8 digits (picture codes have 6)

/* 25 common colours (index 0..24). "No colour" is -1 in the browser / null in the session. */
$PALETTE = [
    ['Black', '#000000'], ['Dark gray', '#595959'], ['Gray', '#a6a6a6'], ['Light gray', '#d9d9d9'], ['White', '#ffffff'],
    ['Red', '#ff0000'], ['Dark red', '#8b0000'], ['Orange', '#ff8000'], ['Yellow', '#ffd800'], ['Lime', '#80ff00'],
    ['Green', '#00a650'], ['Dark green', '#006400'], ['Teal', '#008080'], ['Cyan', '#00ffff'], ['Sky blue', '#87ceeb'],
    ['Blue', '#0000ff'], ['Navy', '#000080'], ['Violet', '#7f00ff'], ['Purple', '#800080'], ['Magenta', '#ff00ff'],
    ['Pink', '#ff8fb8'], ['Brown', '#8b4513'], ['Tan', '#d2b48c'], ['Peach', '#ffcba4'], ['Salmon', '#fa8072'],
];

/*
 * Session state. Pixels are stored as a string, one character per pixel
 * (row by row): '-' = no colour, 'a'..'y' = palette index 0..24.
 */
if (!isset($_SESSION['s']) || !is_string($_SESSION['s']['px'] ?? null)) {
    $_SESSION['s'] = [
        'w' => 32, 'h' => 32,
        'px' => str_repeat('-', 32 * 32),
        'color' => 0,
        'grid' => true,
        'labels' => true,
        'hl' => true,
        'coding' => false,
        'preview' => false,
    ];
}

/* ---------- configuration / helpers ---------- */
/** Read a setting from ww_config.php (falls back to the defaults below if the file or a key is missing). */
function conf(string $key)
{
    static $c = null;
    if ($c === null) {
        $c = [
            'db_host' => '127.0.0.1', 'db_port' => 3306, 'db_name' => 'pixelart',
            'db_user' => 'root', 'db_pass' => '', 'db_charset' => 'utf8mb4',
            'db_table' => 'pixel_art', 'db_sessions_table' => 'pixel_sessions', 'boss_code' => '',
        ];
        $file = __DIR__ . '/ww_config.php';
        if (is_file($file)) {
            $loaded = require $file;
            if (is_array($loaded)) $c = array_replace($c, $loaded);
        }
    }
    return $c[$key];
}

function out(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body);
    exit;
}

/** Is $d a well-formed editor state? */
function validState($d, int $nColors): bool
{
    return is_array($d)
        && isset($d['w'], $d['h'], $d['px'])
        && is_int($d['w']) && is_int($d['h'])
        && $d['w'] >= MIN_SIZE && $d['w'] <= MAX_SIZE
        && $d['h'] >= MIN_SIZE && $d['h'] <= MAX_SIZE
        && is_string($d['px']) && strlen($d['px']) === $d['w'] * $d['h']
        && preg_match('/^[a-y-]+$/', $d['px']) === 1
        && ($d['color'] === null || (is_int($d['color']) && $d['color'] >= 0 && $d['color'] < $nColors));
}

/** Write a validated state into the session. Option toggles are only accepted from the boss. */
function storeState(array $d, bool $boss): void
{
    $o = $_SESSION['s'];
    if ($boss && (!empty($d['coding']) || empty($d['game']))) unset($_SESSION['game']);   // live coding / an uploaded image replace the game's code
    $_SESSION['s'] = [
        'w' => $d['w'], 'h' => $d['h'], 'px' => $d['px'], 'color' => $d['color'],
        'grid'   => $boss ? !empty($d['grid'])   : $o['grid'],
        'labels' => $boss ? !empty($d['labels']) : $o['labels'],
        'hl'     => $boss ? !empty($d['hl'])     : $o['hl'],
        'coding' => $boss ? !empty($d['coding']) : ($o['coding'] ?? false),
        'preview' => $boss ? !empty($d['preview']) : ($o['preview'] ?? false),
    ];
}

/**
 * The pixel code: one line per row, "<count><colour>" runs separated by spaces, e.g. "3a 5- 24f".
 * Colour is 'a'..'y' (palette index 0..24) or '-' for no colour. Every row covers all columns;
 * blank rows at the bottom are omitted.
 */
function pixelCode(string $px, int $w, int $h): string
{
    $last = -1;
    for ($y = $h - 1; $y >= 0; $y--) {
        if (strspn(substr($px, $y * $w, $w), '-') < $w) { $last = $y; break; }
    }
    $lines = [];
    for ($y = 0; $y <= $last; $y++) {
        $row = substr($px, $y * $w, $w);
        $runs = [];
        for ($x = 0; $x < $w;) {
            $c = $row[$x];
            $n = 1;
            while ($x + $n < $w && $row[$x + $n] === $c) $n++;
            $runs[] = $n . $c;
            $x += $n;
        }
        $lines[] = implode(' ', $runs);
    }
    return implode("\n", $lines);
}

/** Connect to MySQL (settings from ww_config.php), make sure the table exists. Returns [PDO, table name]. */
/** Connect to MySQL, make sure both tables exist. Returns [PDO, pictures table, saved-work table]. */
function dbConnect(): array
{
    $table = (string)conf('db_table');
    if (preg_match('/^[A-Za-z0-9_]+$/', $table) !== 1) {
        throw new RuntimeException('Invalid db_table in ww_config.php');
    }
    $sessions = (string)conf('db_sessions_table');
    if (preg_match('/^[A-Za-z0-9_]+$/', $sessions) !== 1) {
        throw new RuntimeException('Invalid db_sessions_table in ww_config.php');
    }
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        conf('db_host'), (int)conf('db_port'), conf('db_name'), conf('db_charset')
    );
    $pdo = new PDO($dsn, (string)conf('db_user'), (string)conf('db_pass'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE IF NOT EXISTS `$table` (
        id INT UNSIGNED NOT NULL PRIMARY KEY,
        width TINYINT UNSIGNED NOT NULL,
        height TINYINT UNSIGNED NOT NULL,
        pixel_code MEDIUMTEXT NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS `$sessions` (
        code INT UNSIGNED NOT NULL PRIMARY KEY,
        picture_id INT UNSIGNED NULL,
        width TINYINT UNSIGNED NOT NULL,
        height TINYINT UNSIGNED NOT NULL,
        work_px MEDIUMTEXT NOT NULL,
        color TINYINT NULL,
        game_code MEDIUMTEXT NULL,
        game_w TINYINT UNSIGNED NULL,
        game_h TINYINT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    return [$pdo, $table, $sessions];
}

/** Insert the code into MySQL under a fresh random six-digit id and return that id. */
function savePixelCode(int $w, int $h, string $code): int
{
    [$pdo, $table] = dbConnect();
    $st = $pdo->prepare("INSERT INTO `$table` (id, width, height, pixel_code) VALUES (?, ?, ?, ?)");
    for ($i = 0; $i < 20; $i++) {
        $id = random_int(100000, 999999);
        try {
            $st->execute([$id, $w, $h, $code]);
            return $id;
        } catch (PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) !== 1062) throw $e;     // 1062 = duplicate id: try another
        }
    }
    throw new RuntimeException('Could not find a free id');
}

/** Fetch a stored picture by its six-digit id, or null if there is none. */
function lookupPixelCode(int $id): ?array
{
    [$pdo, $table] = dbConnect();
    $st = $pdo->prepare("SELECT width, height, pixel_code FROM `$table` WHERE id = ?");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ? ['w' => (int)$r['width'], 'h' => (int)$r['height'], 'code' => (string)$r['pixel_code']] : null;
}

/** The newest $limit stored pictures (for the boss gallery) plus the total number stored. */
function listPixelCodes(int $limit): array
{
    [$pdo, $table] = dbConnect();
    $total = (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
    $limit = max(1, $limit);                                         // already an int: safe to inline
    $rows = $pdo->query("SELECT id, width, height, pixel_code, created_at FROM `$table` ORDER BY created_at DESC, id DESC LIMIT $limit")
                ->fetchAll(PDO::FETCH_ASSOC);
    $items = [];
    foreach ($rows as $r) {
        $items[] = ['id' => (int)$r['id'], 'w' => (int)$r['width'], 'h' => (int)$r['height'],
                    'code' => (string)$r['pixel_code'], 'created' => (string)$r['created_at']];
    }
    return ['total' => $total, 'items' => $items];
}

/** Delete a stored picture. Returns true if a row was removed. */
function deletePixelCode(int $id): bool
{
    [$pdo, $table] = dbConnect();
    $st = $pdo->prepare("DELETE FROM `$table` WHERE id = ?");
    $st->execute([$id]);
    return $st->rowCount() > 0;
}

/** Save or overwrite the player's work. The code stays the same for as long as they work on the same picture. */
function saveWork(array $d): int
{
    [$pdo, , $tbl] = dbConnect();
    $game = $_SESSION['game'] ?? null;
    $pic = $game ? (int)$game['id'] : 0;
    $row = [
        $game ? $pic : null, $d['w'], $d['h'], $d['px'], $d['color'],
        $game ? (string)$game['code'] : null,
        $game ? (int)($game['w'] ?? $d['w']) : null,
        $game ? (int)($game['h'] ?? $d['h']) : null,
    ];
    $code = isset($_SESSION['work_code']) ? (int)$_SESSION['work_code'] : null;
    if ($code !== null && ($_SESSION['work_pic'] ?? -1) === $pic) {
        $st = $pdo->prepare("INSERT INTO `$tbl` (code, picture_id, width, height, work_px, color, game_code, game_w, game_h)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE picture_id = VALUES(picture_id), width = VALUES(width), height = VALUES(height),
                work_px = VALUES(work_px), color = VALUES(color), game_code = VALUES(game_code),
                game_w = VALUES(game_w), game_h = VALUES(game_h)");
        $st->execute(array_merge([$code], $row));                    // same code: overwrite (or re-create if the boss deleted it)
    } else {
        $st = $pdo->prepare("INSERT INTO `$tbl` (code, picture_id, width, height, work_px, color, game_code, game_w, game_h)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        for ($i = 0; ; $i++) {                                       // first save of this picture: pick a free random code
            $code = random_int(WORK_MIN, WORK_MAX);
            try {
                $st->execute(array_merge([$code], $row));
                break;
            } catch (PDOException $e) {
                if ((int)($e->errorInfo[1] ?? 0) !== 1062 || $i >= 19) throw $e;
            }
        }
    }
    $_SESSION['work_code'] = $code;
    $_SESSION['work_pic'] = $pic;
    return $code;
}

/** One saved-work row by code, or null. */
function lookupWork(int $code): ?array
{
    [$pdo, , $tbl] = dbConnect();
    $st = $pdo->prepare("SELECT code, picture_id, width, height, work_px, color, game_code, game_w, game_h FROM `$tbl` WHERE code = ?");
    $st->execute([$code]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/** Percentage of the target picture that the saved work already matches (same rule as the on-screen gauge). */
function workProgress(string $px, int $w, int $h, ?string $gameCode, ?int $gw, ?int $gh): ?int
{
    if ($gameCode === null) return null;                             // freehand work has no target
    if ($gw !== $w || $gh !== $h) return 0;
    $target = str_repeat('-', $w * $h);
    if ($gameCode !== '') {
        $y = 0;
        foreach (explode("\n", $gameCode) as $line) {
            if ($y >= $h) break;
            $x = 0;
            foreach (explode(' ', $line) as $tok) {
                if (preg_match('/^(\d+)([a-y-])$/', $tok, $m) !== 1) continue;
                $n = min((int)$m[1], $w - $x);
                for ($k = 0; $k < $n; $k++) $target[$y * $w + $x + $k] = $m[2];
                $x += $n;
            }
            $y++;
        }
    }
    $base = substr_count($target, '-');
    $match = 0;
    for ($i = 0, $len = $w * $h; $i < $len; $i++) if ($px[$i] === $target[$i]) $match++;
    $den = $w * $h - $base;
    if ($den > 0) return max(0, (int)floor(($match - $base) / $den * 100));
    return $match === $w * $h ? 100 : 0;
}

/** The newest $limit saved-work rows (for the boss "Sketchbook") plus the total number. */
function listWork(int $limit): array
{
    [$pdo, , $tbl] = dbConnect();
    $total = (int)$pdo->query("SELECT COUNT(*) FROM `$tbl`")->fetchColumn();
    $limit = max(1, $limit);
    $rows = $pdo->query("SELECT code, picture_id, width, height, work_px, game_code, game_w, game_h, updated_at FROM `$tbl` ORDER BY updated_at DESC, code DESC LIMIT $limit")
                ->fetchAll(PDO::FETCH_ASSOC);
    $items = [];
    foreach ($rows as $r) {
        $w = (int)$r['width'];
        $h = (int)$r['height'];
        $items[] = [
            'code' => (int)$r['code'],
            'picture' => $r['picture_id'] === null ? null : (int)$r['picture_id'],
            'w' => $w, 'h' => $h, 'px' => (string)$r['work_px'],
            'pct' => workProgress((string)$r['work_px'], $w, $h,
                                  $r['game_code'] === null ? null : (string)$r['game_code'],
                                  $r['game_w'] === null ? null : (int)$r['game_w'],
                                  $r['game_h'] === null ? null : (int)$r['game_h']),
            'updated' => (string)$r['updated_at'],
        ];
    }
    return ['total' => $total, 'items' => $items];
}

function deleteWork(int $code): bool
{
    [$pdo, , $tbl] = dbConnect();
    $st = $pdo->prepare("DELETE FROM `$tbl` WHERE code = ?");
    $st->execute([$code]);
    return $st->rowCount() > 0;
}

/** Delete every saved-work row; returns how many were removed. */
function clearWork(): int
{
    [$pdo, , $tbl] = dbConnect();
    return (int)$pdo->exec("DELETE FROM `$tbl`");
}

/** Is $code a well-formed pixel code for a $w x $h picture? (every line must cover exactly $w columns) */
function validCode(string $code, int $w, int $h): bool
{
    if ($code === '') return true;                                   // a completely blank picture
    $lines = explode("\n", $code);
    if (count($lines) > $h) return false;
    foreach ($lines as $line) {
        if (preg_match('/^\d+[a-y-]( \d+[a-y-])*$/', $line) !== 1) return false;
        preg_match_all('/(\d+)[a-y-]/', $line, $m);
        if (array_sum(array_map('intval', $m[1])) !== $w) return false;
    }
    return true;
}

/* ---------- JSON endpoints (POST ?api=...) ---------- */
$api = $_GET['api'] ?? '';
if ($api !== '' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $d = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($d)) out(400, ['ok' => false]);
    $boss = !empty($_SESSION['boss']);
    $nColors = count($PALETTE);

    switch ($api) {
        case 'auth':                                                 // unlock the boss panel
            $f = $_SESSION['auth_fail'] ?? ['n' => 0, 't' => 0];
            if ($f['n'] >= 5 && time() - $f['t'] < 60) out(429, ['ok' => false]);
            if ($f['n'] >= 5) $f = ['n' => 0, 't' => 0];
            $code = $d['code'] ?? null;
            $real = (string)conf('boss_code');
            if ($real !== '' && is_string($code) && hash_equals($real, $code)) {
                session_regenerate_id(true);
                $_SESSION['boss'] = true;
                unset($_SESSION['auth_fail']);
                out(200, ['ok' => true]);
            }
            $f['n']++;
            $f['t'] = time();
            $_SESSION['auth_fail'] = $f;
            sleep(1);
            out(403, ['ok' => false]);
            break;

        case 'save':                                                 // background autosave (and "lock")
            if (!validState($d, $nColors)) out(400, ['ok' => false]);
            storeState($d, $boss);
            if ($boss && !empty($d['lock'])) unset($_SESSION['boss']);
            out(200, ['ok' => true]);
            break;

        case 'load':                                                 // load a picture's code as the game (canvas stays blank)
            $f = $_SESSION['load_fail'] ?? ['n' => 0, 't' => 0];
            if ($f['n'] >= 10 && time() - $f['t'] < 60) out(429, ['ok' => false]);
            if ($f['n'] >= 10) $f = ['n' => 0, 't' => 0];
            $id = $d['id'] ?? null;
            if (!is_int($id) || $id < 100000 || $id > 999999) out(400, ['ok' => false]);
            try {
                $rec = lookupPixelCode($id);
            } catch (Throwable $e) {
                error_log('pixel art load failed: ' . $e->getMessage());
                out(500, ['ok' => false, 'error' => 'database']);
            }
            if ($rec === null) {
                $f['n']++;
                $f['t'] = time();
                $_SESSION['load_fail'] = $f;
                out(404, ['ok' => false]);
            }
            if (!validCode($rec['code'], $rec['w'], $rec['h'])) out(500, ['ok' => false, 'error' => 'corrupt']);
            unset($_SESSION['load_fail']);
            $o = $_SESSION['s'];
            $_SESSION['s'] = [                                      // blank canvas at the picture's resolution
                'w' => $rec['w'], 'h' => $rec['h'], 'px' => str_repeat('-', $rec['w'] * $rec['h']),
                'color' => $o['color'], 'grid' => $o['grid'], 'labels' => $o['labels'], 'hl' => $o['hl'],
                'preview' => $o['preview'] ?? false,
                'coding' => false,                                  // live coding would clash with the game's code
            ];
            unset($_SESSION['work_code'], $_SESSION['work_pic']);   // a new picture gets its own saved-work code
            $_SESSION['game'] = ['id' => $id, 'code' => $rec['code'], 'w' => $rec['w'], 'h' => $rec['h']];
            out(200, ['ok' => true, 'id' => $id, 'w' => $rec['w'], 'h' => $rec['h'], 'code' => $rec['code']]);
            break;

        case 'boss-save':                                            // store the pixel code in MySQL
            if (!$boss) out(403, ['ok' => false]);
            if (!validState($d, $nColors)) out(400, ['ok' => false]);
            storeState($d, true);
            try {
                $id = savePixelCode($d['w'], $d['h'], pixelCode($d['px'], $d['w'], $d['h']));
            } catch (Throwable $e) {
                error_log('pixel art save failed: ' . $e->getMessage());
                out(500, ['ok' => false, 'error' => 'database']);
            }
            out(200, ['ok' => true, 'id' => $id]);
            break;

        case 'gallery':                                              // boss: every stored picture, newest first
            if (!$boss) out(403, ['ok' => false]);
            try {
                $g = listPixelCodes(200);
            } catch (Throwable $e) {
                error_log('pixel art gallery failed: ' . $e->getMessage());
                out(500, ['ok' => false, 'error' => 'database']);
            }
            out(200, ['ok' => true, 'total' => $g['total'], 'items' => $g['items']]);
            break;

        case 'delete':                                               // boss: remove one stored picture
            if (!$boss) out(403, ['ok' => false]);
            $id = $d['id'] ?? null;
            if (!is_int($id) || $id < 100000 || $id > 999999) out(400, ['ok' => false]);
            try {
                $gone = deletePixelCode($id);
            } catch (Throwable $e) {
                error_log('pixel art delete failed: ' . $e->getMessage());
                out(500, ['ok' => false, 'error' => 'database']);
            }
            out(200, ['ok' => true, 'deleted' => $gone]);
            break;

        case 'work-save':                                            // player: save / overwrite my work, returns my code
            if (!validState($d, $nColors)) out(400, ['ok' => false]);
            storeState($d, $boss);
            try {
                $wcode = saveWork($d);
            } catch (Throwable $e) {
                error_log('pixel art work save failed: ' . $e->getMessage());
                out(500, ['ok' => false, 'error' => 'database']);
            }
            out(200, ['ok' => true, 'code' => $wcode]);
            break;

        case 'restore':                                              // player: come back to saved work with its code
            $f = $_SESSION['load_fail'] ?? ['n' => 0, 't' => 0];
            if ($f['n'] >= 10 && time() - $f['t'] < 60) out(429, ['ok' => false]);
            if ($f['n'] >= 10) $f = ['n' => 0, 't' => 0];
            $wc = $d['code'] ?? null;
            if (!is_int($wc) || $wc < WORK_MIN || $wc > WORK_MAX) out(400, ['ok' => false]);
            try {
                $r = lookupWork($wc);
            } catch (Throwable $e) {
                error_log('pixel art restore failed: ' . $e->getMessage());
                out(500, ['ok' => false, 'error' => 'database']);
            }
            if ($r === null) {
                $f['n']++;
                $f['t'] = time();
                $_SESSION['load_fail'] = $f;
                out(404, ['ok' => false]);
            }
            $rw = (int)$r['width'];
            $rh = (int)$r['height'];
            $rpx = (string)$r['work_px'];
            $gcode = $r['game_code'] === null ? null : (string)$r['game_code'];
            $gw = $r['game_w'] === null ? $rw : (int)$r['game_w'];
            $gh = $r['game_h'] === null ? $rh : (int)$r['game_h'];
            if (strlen($rpx) !== $rw * $rh || preg_match('/^[a-y-]+$/', $rpx) !== 1
                || ($gcode !== null && !validCode($gcode, $gw, $gh))) {
                out(500, ['ok' => false, 'error' => 'corrupt']);
            }
            unset($_SESSION['load_fail']);
            $o = $_SESSION['s'];
            $rcolor = $r['color'] === null ? null : (int)$r['color'];
            $rpic = $r['picture_id'] === null ? 0 : (int)$r['picture_id'];
            $_SESSION['s'] = [
                'w' => $rw, 'h' => $rh, 'px' => $rpx, 'color' => $rcolor,
                'grid' => $o['grid'], 'labels' => $o['labels'], 'hl' => $o['hl'], 'preview' => $o['preview'] ?? false,
                'coding' => $gcode !== null ? false : ($o['coding'] ?? false),
            ];
            $rgame = $gcode !== null ? ['id' => $rpic, 'code' => $gcode, 'w' => $gw, 'h' => $gh] : null;
            if ($rgame) { $_SESSION['game'] = $rgame; } else { unset($_SESSION['game']); }
            $_SESSION['work_code'] = $wc;
            $_SESSION['work_pic'] = $rgame ? $rpic : 0;
            out(200, ['ok' => true, 'code' => $wc, 'w' => $rw, 'h' => $rh, 'px' => $rpx, 'color' => $rcolor,
                      'coding' => $_SESSION['s']['coding'], 'game' => $rgame]);
            break;

        case 'new':                                                  // "New" button: fresh empty canvas, no picture, no saved-work code
            $o = $_SESSION['s'];
            $_SESSION['s'] = [
                'w' => $o['w'], 'h' => $o['h'], 'px' => str_repeat('-', $o['w'] * $o['h']), 'color' => $o['color'],
                'grid' => $o['grid'], 'labels' => $o['labels'], 'hl' => $o['hl'],
                'coding' => $o['coding'] ?? false, 'preview' => $o['preview'] ?? false,
            ];
            unset($_SESSION['game'], $_SESSION['work_code'], $_SESSION['work_pic']);
            out(200, ['ok' => true]);
            break;

        case 'newwork':                                              // the canvas now holds a different picture
            unset($_SESSION['work_code'], $_SESSION['work_pic']);
            out(200, ['ok' => true]);
            break;

        case 'sessions':                                             // boss: all saved work, newest first
            if (!$boss) out(403, ['ok' => false]);
            try {
                $g = listWork(200);
            } catch (Throwable $e) {
                error_log('pixel art sketchbook failed: ' . $e->getMessage());
                out(500, ['ok' => false, 'error' => 'database']);
            }
            out(200, ['ok' => true, 'total' => $g['total'], 'items' => $g['items']]);
            break;

        case 'session-delete':                                       // boss: delete one saved work
            if (!$boss) out(403, ['ok' => false]);
            $wc = $d['code'] ?? null;
            if (!is_int($wc) || $wc < WORK_MIN || $wc > WORK_MAX) out(400, ['ok' => false]);
            try {
                $gone = deleteWork($wc);
            } catch (Throwable $e) {
                error_log('pixel art session delete failed: ' . $e->getMessage());
                out(500, ['ok' => false, 'error' => 'database']);
            }
            out(200, ['ok' => true, 'deleted' => $gone]);
            break;

        case 'session-clear':                                        // boss: delete ALL saved work
            if (!$boss) out(403, ['ok' => false]);
            try {
                $n = clearWork();
            } catch (Throwable $e) {
                error_log('pixel art session clear failed: ' . $e->getMessage());
                out(500, ['ok' => false, 'error' => 'database']);
            }
            out(200, ['ok' => true, 'deleted' => $n]);
            break;

        default:
            out(404, ['ok' => false]);
    }
}

$isBoss = !empty($_SESSION['boss']);
header('Cache-Control: no-store');
$S = $_SESSION['s'];
$S['coding'] = $S['coding'] ?? false;
$S['preview'] = $S['preview'] ?? false;
$workCode = isset($_SESSION['work_code']) ? (int)$_SESSION['work_code'] : null;
$game = $_SESSION['game'] ?? null;
if ($game && $S['coding']) { unset($_SESSION['game']); $game = null; }   // never both at once
function onoff(bool $b): string { return $b ? 'ON' : 'OFF'; }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Pixel Art</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
:root { --chk1: #d4d4d4; --chk2: #a6a6a6; --hl: #ff2d7a; }
* { box-sizing: border-box; }
[hidden] { display: none !important; }
body { margin: 0; font: 14px/1.4 system-ui, sans-serif; background: #2b2d31; color: #e6e6e6; }
header { padding: 10px 20px; background: #1e1f22; font-weight: 600; letter-spacing: .5px; display: flex; justify-content: space-between; }
#status { font-weight: 400; font-size: 12px; color: #8a8; letter-spacing: 0; }
#status.busy { color: #cc8; } #status.err { color: #e66; }
main { display: flex; gap: 24px; padding: 20px; align-items: flex-start; }
.stage { flex: 1 1 auto; overflow: auto; min-width: 0; display: flex; gap: 16px; align-items: flex-start; }
#wrap { flex: none; }
.coding { flex: 0 1 auto; width: max-content; min-width: 160px; background: #383a40; border-radius: 8px; padding: 10px; }
.coding[hidden] { display: none; }
.coding h2 { margin: 0 0 8px; font-size: 12px; text-transform: uppercase; letter-spacing: 1px; color: #aab; }
#codelines { overflow: auto; scrollbar-gutter: stable; font: 12px/1.3 ui-monospace, Menlo, Consolas, monospace; }
.cl { display: flex; flex-wrap: nowrap; white-space: nowrap; width: max-content; min-width: 100%; align-items: center; gap: 2px 8px; padding: 2px 0; border-bottom: 1px solid rgba(255,255,255,.06); }
.cl[hidden] { display: none; }
.cl.hot { background: rgba(255, 45, 122, .35); box-shadow: inset 0 0 0 1px var(--hl); }
.cl.hot .cn { color: #fff; }
.cn { flex: none; width: 26px; text-align: right; color: #778; margin-right: 2px; }
.run { display: inline-flex; flex: none; align-items: center; gap: 3px; }
.run i { display: inline-block; width: 12px; height: 12px; border: 1px solid #1e1f22; border-radius: 2px; }
.run i.nc { background: repeating-conic-gradient(var(--chk1) 0 25%, var(--chk2) 0 50%) 0 0 / 6px 6px; }
.codehint { display: block; width: 0; min-width: 100%; margin: 8px 0 0; }   /* wraps to the panel width instead of widening it */
#wrap { position: relative; }
#base, #over { display: block; }
#base { cursor: crosshair; touch-action: none; }
#over { position: absolute; left: 0; top: 0; pointer-events: none; }
aside { flex: 0 0 280px; width: 280px; position: sticky; top: 12px; display: flex; flex-direction: column; gap: 14px; }
.box { background: #383a40; border-radius: 8px; padding: 12px; }
.box h2 { margin: 0 0 8px; font-size: 12px; text-transform: uppercase; letter-spacing: 1px; color: #aab; }

.gbar { position: relative; height: 28px; background: #1e1f22; border-radius: 6px; overflow: hidden; }
.gfill { height: 100%; width: 0; background: #5865f2; transition: width .15s; }
.gbar span { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; font-weight: 700; color: #fff; text-shadow: 0 1px 2px rgba(0,0,0,.6); }
#gauge.done .gfill { background: #2e8b57; }
#gauge.done .msg { color: #8c8; }

.palette { display: grid; grid-template-columns: repeat(7, 1fr); gap: 5px; }
.sw { aspect-ratio: 1; border: 2px solid #1e1f22; border-radius: 4px; cursor: pointer; padding: 0; }
.sw.sel { outline: 3px solid #fff; outline-offset: 1px; }
.sw.none { background: linear-gradient(135deg, transparent 45%, #e33 45%, #e33 55%, transparent 55%),
  repeating-conic-gradient(var(--chk1) 0 25%, var(--chk2) 0 50%) 0 0 / 10px 10px; }
.current { margin-top: 8px; font-size: 12px; color: #aab; }
.row { display: flex; gap: 8px; align-items: center; margin-bottom: 8px; }
.row label { flex: 1; }
input[type=number] { width: 70px; padding: 4px 6px; border-radius: 4px; border: 1px solid #1e1f22; background: #1e1f22; color: #fff; }
.btn { width: 100%; padding: 7px 10px; border: 0; border-radius: 6px; background: #5865f2; color: #fff; cursor: pointer; font: inherit; }
.btn.t { display: flex; justify-content: space-between; background: #4a4d55; margin-bottom: 6px; }
.btn.t b { color: #888; } .btn.t.on b { color: #6f6; }
.btn.ghost { background: #4a4d55; margin-top: 6px; }
small { color: #99a; }
input[type=password], input[type=text] { flex: 1; min-width: 0; padding: 6px 8px; border-radius: 4px; border: 1px solid #1e1f22; background: #1e1f22; color: #fff; font: inherit; }
.btn.inline { width: auto; }
.btn.save { background: #2e8b57; margin-top: 10px; }
.filebtn { display: block; text-align: center; margin-top: 10px; }
.msg { margin-top: 6px; min-height: 1.2em; font-size: 12px; color: #aab; }
.msg.err { color: #e66; } .msg.ok { color: #8c8; }
.msg b { color: #fff; font-size: 15px; letter-spacing: 1px; }

.modal { position: fixed; inset: 0; z-index: 50; background: rgba(0, 0, 0, .65); display: flex; align-items: center; justify-content: center; padding: 16px; }
.gpanel { background: #2b2d31; border-radius: 10px; width: min(980px, 100%); max-height: 90vh; display: flex; flex-direction: column; box-shadow: 0 10px 40px rgba(0, 0, 0, .5); }
.ghead { display: flex; justify-content: space-between; align-items: center; padding: 12px 16px 4px; }
.ghead h2 { margin: 0; font-size: 14px; letter-spacing: 1px; text-transform: uppercase; color: #cfd; }
.gclose { border: 0; background: transparent; color: #ccd; font-size: 18px; cursor: pointer; padding: 2px 8px; border-radius: 4px; }
.gclose:hover { background: #4a4d55; color: #fff; }
#gmsg { padding: 0 16px; }
.ggrid { overflow: auto; padding: 12px 16px 16px; display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 12px; align-content: start; }
.gcard { position: relative; background: #383a40; border-radius: 8px; padding: 10px; display: flex; flex-direction: column; align-items: center; gap: 4px; }
.gthumb { display: block; image-rendering: pixelated; max-width: 100%; border: 1px solid #111; background: #fff; }
.gid { font: 700 18px/1.2 ui-monospace, Menlo, Consolas, monospace; letter-spacing: 2px; color: #fff; margin-top: 4px; }
.gmeta { font-size: 11px; color: #99a; }
.gcard details { width: 100%; font-size: 11px; color: #aab; }
.gcard summary { cursor: pointer; text-align: center; }
.gcard pre { margin: 6px 0 0; max-height: 120px; overflow: auto; background: #1e1f22; border-radius: 4px; padding: 6px; font: 11px/1.3 ui-monospace, Menlo, Consolas, monospace; color: #cde; white-space: pre; }
.gdel { position: absolute; top: 6px; right: 6px; width: 28px; height: 28px; border: 0; border-radius: 50%; background: rgba(30, 31, 34, .85); cursor: pointer; font-size: 14px; line-height: 1; }
.gdel:hover { background: #c0392b; }
.gdel:disabled { opacity: .5; cursor: default; }
.pvbox { flex: none; background: #383a40; border-radius: 8px; padding: 8px; display: flex; flex-direction: column; gap: 6px; align-items: center; }
#pv { display: block; image-rendering: pixelated; border: 1px solid #111; background: #fff; }
.mycode { margin-top: 8px; background: #1e1f22; border-radius: 6px; padding: 8px; font-size: 12px; color: #aab; display: flex; flex-direction: column; gap: 2px; }
.mycode b { font: 700 20px/1.2 ui-monospace, Menlo, Consolas, monospace; letter-spacing: 2px; color: #fff; }
.btn.danger { background: #a33; }
.gactions { display: flex; align-items: center; gap: 8px; }
.brand { display: flex; align-items: center; gap: 14px; }
.newbtn { border: 0; border-radius: 6px; background: #5865f2; color: #fff; font: 600 13px/1 system-ui, sans-serif; padding: 6px 14px; cursor: pointer; }
.newbtn:hover { background: #4752c4; }
.newbtn:disabled { opacity: .6; cursor: default; }
.ndlg { background: #2b2d31; border-radius: 16px; width: min(400px, 100%); padding: 20px 22px 22px; text-align: center; box-shadow: 0 10px 40px rgba(0, 0, 0, .55); }
.ndart { display: block; width: min(240px, 80%); margin: 0 auto 6px; }
.ndlg h2 { margin: 6px 0 4px; font-size: 22px; letter-spacing: 0; text-transform: none; color: #fff; }
.ndlg p { margin: 0 0 14px; color: #cfd2d8; font-size: 15px; }
.ndcode { margin: 0 0 14px; padding: 10px 12px; border: 2px solid #ffd800; border-radius: 12px; background: #1e1f22; box-shadow: 0 0 14px rgba(255, 216, 0, .35); display: flex; flex-direction: column; gap: 2px; }
.ndcode span { font-size: 12px; text-transform: uppercase; letter-spacing: 1px; color: #ffd800; }
.ndcode b { font: 700 34px/1.2 ui-monospace, Menlo, Consolas, monospace; letter-spacing: 4px; color: #ffd800; }
.ndcode small { color: #cfd2d8; font-size: 13px; }
.ndwarn { margin: 0 0 14px; padding: 10px 12px; border: 1px solid #e0a000; border-radius: 12px; background: rgba(255, 170, 0, .14); color: #ffd27a; font-size: 14px; }
.ndwarn .btn { margin-top: 8px; }
.ndbtns { display: flex; gap: 10px; }
.ndbtns .btn { flex: 1; width: auto; padding: 10px 8px; font-size: 14px; }
#tip { position: fixed; z-index: 100; pointer-events: none; white-space: nowrap; background: #111; color: #fff; font: 600 12px/1 system-ui, sans-serif;
  padding: 6px 9px; border-radius: 6px; border: 1px solid rgba(255, 255, 255, .3); box-shadow: 0 2px 8px rgba(0, 0, 0, .55); }
</style>
</head>
<body>
<header>
  <span class="brand"><span>🎨 Pixel Art</span><button type="button" class="newbtn" id="newBtn" title="Start a new picture">New</button></span>
  <span id="status">Saved</span>
</header>
<main>
  <section class="stage">
    <div id="wrap">
      <canvas id="base"></canvas>
      <canvas id="over"></canvas>
    </div>
    <div class="pvbox" id="pvbox" hidden>
      <canvas id="pv"></canvas>
      <small>Picture to copy (½ size)</small>
    </div>
    <div class="coding" id="coding" hidden>
      <h2 id="codeTitle">Pixel coding</h2>
      <div id="codelines"></div>
      <small class="codehint" id="codeHint"></small>
    </div>
  </section>

  <aside>
    <div class="box" id="gauge" hidden>
      <h2>Progress</h2>
      <div class="gbar"><div class="gfill" id="gfill"></div><span id="gtext">0%</span></div>
      <div class="msg" id="gnote"></div>
    </div>

    <div class="box">
      <h2>Resolution</h2>
      <div class="row">
        <label>Width <input type="number" id="inW" min="<?= MIN_SIZE ?>" max="<?= MAX_SIZE ?>"></label>
        <label>Height <input type="number" id="inH" min="<?= MIN_SIZE ?>" max="<?= MAX_SIZE ?>"></label>
      </div>
      <button type="button" class="btn" id="apply">Apply</button>
      <small><?= MIN_SIZE ?>×<?= MIN_SIZE ?> to <?= MAX_SIZE ?>×<?= MAX_SIZE ?>; artwork is kept where it fits.</small>
    </div>

    <div class="box">
      <h2>Palette</h2>
      <div class="palette" id="palette">
        <button type="button" class="sw none" data-c="-1" data-name="No colour (erase)" data-tip="No colour (eraser)" aria-label="No colour (eraser)"></button>
<?php foreach ($PALETTE as $i => $c): ?>
        <button type="button" class="sw" data-c="<?= $i ?>" data-name="<?= $c[0] ?>" data-tip="<?= $c[0] ?>" aria-label="<?= $c[0] ?>" style="background:<?= $c[1] ?>"></button>
<?php endforeach; ?>
      </div>
      <div class="current">Pen: <span id="penname"></span></div>
      <button type="button" class="btn ghost" id="clear">Clear canvas</button>
    </div>

    <div class="box" id="game">
      <h2>Code</h2>
      <div class="row">
        <input type="text" id="gameCode" placeholder="picture or saved code" inputmode="numeric" maxlength="8" autocomplete="off">
        <button type="button" class="btn inline" id="loadCode">Load</button>
      </div>
      <div class="msg" id="gameMsg"></div>
      <small>6 digits: a picture to copy. 8 digits: your saved work.</small>
      <button type="button" class="btn ghost" id="saveWork">Save my work</button>
      <div class="msg" id="workMsg"></div>
      <div class="mycode" id="myCode" hidden>
        <span>Your code</span><b id="myCodeNum"></b>
        <small>Keep it to come back to this picture later. Saving again overwrites it.</small>
      </div>
    </div>

    <div class="box" id="boss">
      <h2>Boss</h2>
      <div id="bossLocked"<?= $isBoss ? ' hidden' : '' ?>>
        <div class="row">
          <input type="password" id="bossCode" placeholder="boss code" autocomplete="off">
          <button type="button" class="btn inline" id="unlock">Unlock</button>
        </div>
        <div class="msg" id="lockMsg"></div>
      </div>
      <div id="bossOpen"<?= $isBoss ? '' : ' hidden' ?>>
        <button type="button" class="btn t" data-t="grid">Grid marks <b></b></button>
        <button type="button" class="btn t" data-t="labels">Row/column numbers <b></b></button>
        <button type="button" class="btn t" data-t="hl">Highlight row/column <b></b></button>
        <button type="button" class="btn t" data-t="coding">Pixel coding <b></b></button>
        <button type="button" class="btn t" data-t="preview">Preview of the picture (½) <b></b></button>
        <label class="btn ghost filebtn">Upload image…<input type="file" id="imgFile" accept="image/*" hidden></label>
        <div class="msg" id="upMsg"></div>
        <button type="button" class="btn save" id="save">Save picture</button>
        <div class="msg" id="saveMsg"></div>
        <button type="button" class="btn ghost" id="openGallery">Gallery</button>
        <button type="button" class="btn ghost" id="openSketch">Sketchbook</button>
        <button type="button" class="btn ghost" id="lock">Lock</button>
      </div>
    </div>
  </aside>
</main>

<div class="modal" id="gallery" hidden>
  <div class="gpanel" role="dialog" aria-modal="true" aria-labelledby="gtitle">
    <div class="ghead">
      <h2 id="gtitle">Gallery</h2>
      <button type="button" class="gclose" id="gclose" title="Close" aria-label="Close">✕</button>
    </div>
    <div class="msg" id="gmsg"></div>
    <div class="ggrid" id="ggrid"></div>
  </div>
</div>

<div class="modal" id="newDlg" hidden>
  <div class="ndlg" role="alertdialog" aria-modal="true" aria-labelledby="ndTitle" aria-describedby="ndText">
    <svg class="ndart" viewBox="0 0 240 120" aria-hidden="true">
      <rect x="14" y="26" width="84" height="84" rx="6" fill="#f4f4f4" stroke="#8b8e96" stroke-width="3"/>
      <rect x="35" y="33" width="14" height="14" fill="#ff3b5c"/><rect x="63" y="33" width="14" height="14" fill="#ff3b5c"/><rect x="21" y="47" width="14" height="14" fill="#ff3b5c"/><rect x="35" y="47" width="14" height="14" fill="#ff3b5c"/><rect x="49" y="47" width="14" height="14" fill="#ff3b5c"/><rect x="63" y="47" width="14" height="14" fill="#ff3b5c"/><rect x="77" y="47" width="14" height="14" fill="#ff3b5c"/><rect x="21" y="61" width="14" height="14" fill="#ff3b5c"/><rect x="35" y="61" width="14" height="14" fill="#ff3b5c"/><rect x="49" y="61" width="14" height="14" fill="#ff3b5c"/><rect x="63" y="61" width="14" height="14" fill="#ff3b5c"/><rect x="77" y="61" width="14" height="14" fill="#ff3b5c"/><rect x="35" y="75" width="14" height="14" fill="#ff3b5c"/><rect x="49" y="75" width="14" height="14" fill="#ff3b5c"/><rect x="63" y="75" width="14" height="14" fill="#ff3b5c"/><rect x="49" y="89" width="14" height="14" fill="#ff3b5c"/>
      <rect x="112" y="42" width="10" height="10" fill="#ff3b5c" transform="rotate(15 117 47)"/>
      <rect x="124" y="60" width="8" height="8" fill="#ff3b5c" transform="rotate(-20 128 64)"/>
      <rect x="135" y="78" width="6" height="6" fill="#ff3b5c" transform="rotate(25 138 81)"/>
      <rect x="158" y="40" width="64" height="9" rx="3" fill="#aeb2bb"/>
      <rect x="180" y="32" width="20" height="9" rx="3" fill="#aeb2bb"/>
      <path d="M163 52 L217 52 L212 106 Q211.5 110 207 110 L173 110 Q168.5 110 168 106 Z" fill="#7d818b"/>
      <rect x="176" y="58" width="4" height="44" rx="2" fill="#565961"/>
      <rect x="188" y="58" width="4" height="44" rx="2" fill="#565961"/>
      <rect x="200" y="58" width="4" height="44" rx="2" fill="#565961"/>
    </svg>
    <h2 id="ndTitle">Start a new picture?</h2>
    <p id="ndText">Everything on the screen will be deleted.</p>
    <div class="ndcode" id="ndCode" hidden>
      <span>Your saved code</span>
      <b id="ndCodeNum"></b>
      <small>Your last saved work is safe. Use this code to open it again.</small>
    </div>
    <div class="ndwarn" id="ndWarn" hidden>
      <span id="ndWarnText"></span>
      <button type="button" class="btn ghost" id="ndSave">Save my work first</button>
    </div>
    <div class="ndbtns">
      <button type="button" class="btn" id="ndCancel">No, keep drawing</button>
      <button type="button" class="btn danger" id="ndOk">Yes, delete it</button>
    </div>
  </div>
</div>

<div class="modal" id="sketch" hidden>
  <div class="gpanel" role="dialog" aria-modal="true" aria-labelledby="stitle">
    <div class="ghead">
      <h2 id="stitle">Sketchbook</h2>
      <div class="gactions">
        <button type="button" class="btn danger inline" id="sclear">Delete all</button>
        <button type="button" class="gclose" id="sclose" title="Close" aria-label="Close">✕</button>
      </div>
    </div>
    <div class="msg" id="smsg"></div>
    <div class="ggrid" id="sgrid"></div>
  </div>
</div>

<div id="tip" role="tooltip" hidden></div>

<script>
(() => {
'use strict';
const MIN = <?= MIN_SIZE ?>, MAX = <?= MAX_SIZE ?>;
const PAL = <?= json_encode(array_column($PALETTE, 1)) ?>;
const NAMES = <?= json_encode(array_column($PALETTE, 0)) ?>;
const init = <?= json_encode([
    'w' => $S['w'], 'h' => $S['h'], 'px' => $S['px'], 'color' => $S['color'],
    'grid' => $S['grid'], 'labels' => $S['labels'], 'hl' => $S['hl'], 'coding' => $S['coding'], 'preview' => $S['preview'], 'workCode' => $workCode,
    'game' => $game ? ['id' => $game['id'], 'code' => $game['code'], 'w' => $game['w'] ?? null, 'h' => $game['h'] ?? null] : null,
]) ?>;

const CHK1 = '#d4d4d4', CHK2 = '#a6a6a6', GRID = 'rgba(0,0,0,.3)', HL = '#ff2d7a', LBL_BG = '#2b2d31';
const LABEL_W = 30, LABEL_H = 16;
const $ = s => document.querySelector(s);
const base = $('#base'), over = $('#over'), wrap = $('#wrap');
const bctx = base.getContext('2d'), octx = over.getContext('2d');

/* ---------- state ---------- */
let w = init.w, h = init.h;
let color = init.color === null ? -1 : init.color;
const opt = { grid: init.grid, labels: init.labels, hl: init.hl, coding: init.coding, preview: init.preview };
let workCode = init.workCode || null;                                  // the player's saved-work code, once they have saved
let game = null;                                                       // the code to replicate (canvas starts blank)
if (init.game) {
  const rows = parseCode(init.game.code);
  game = { id: init.game.id, rows,
           w: init.game.w || (rows[0] ? rows[0].reduce((t, r) => t + r[0], 0) : init.w),
           h: init.game.h || init.h };
}
let px = new Int8Array(w * h);
for (let i = 0; i < px.length; i++) px[i] = init.px[i] === '-' ? -1 : init.px.charCodeAt(i) - 97;

let cell = 16, offX = 0, offY = 0, cw = 0, ch = 0, hx = -1, hy = -1;

/* ---------- background saving ---------- */
const statusEl = $('#status');
let dirty = false, inflight = false, timer = null;
const payload = (lock) => {
  const a = new Array(px.length);
  for (let i = 0; i < px.length; i++) a[i] = px[i] < 0 ? '-' : String.fromCharCode(97 + px[i]);
  return JSON.stringify({ w, h, px: a.join(''), color: color < 0 ? null : color, grid: opt.grid, labels: opt.labels, hl: opt.hl, coding: opt.coding, preview: opt.preview, game: !!game, lock: !!lock });
};
const setStatus = (t, cls) => { statusEl.textContent = t; statusEl.className = cls || ''; };
function markDirty() {
  dirty = true;
  setStatus('Unsaved…', 'busy');
  clearTimeout(timer);
  timer = setTimeout(flush, 400);
}
function flush() {
  if (inflight || !dirty) return;
  inflight = true; dirty = false;
  let failed = false;
  setStatus('Saving…', 'busy');
  fetch('?api=save', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: payload(), credentials: 'same-origin' })
    .then(r => { if (!r.ok) throw new Error(r.status); })
    .then(() => { if (!dirty) setStatus('Saved'); })
    .catch(() => { failed = true; dirty = true; setStatus('Save failed – retrying', 'err'); clearTimeout(timer); timer = setTimeout(flush, 3000); })
    .finally(() => {
      inflight = false;
      if (dirty && !failed) { clearTimeout(timer); timer = setTimeout(flush, 100); }  // edits made while saving
    });
}
addEventListener('pagehide', () => {
  if (dirty) navigator.sendBeacon('?api=save', new Blob([payload()], { type: 'application/json' }));
});
document.addEventListener('visibilitychange', () => { if (document.hidden && dirty) { clearTimeout(timer); flush(); } });

/* ---------- drawing ---------- */
function labelStep() {
  for (const s of [1, 2, 5, 10]) if (s * cell >= 24) return s;
  return 10;
}
let step = 1;
function labelCol(ctx, i, hot) {
  const X = offX + i * cell;
  ctx.fillStyle = hot ? HL : LBL_BG; ctx.fillRect(X, 0, cell, offY);
  if ((i + 1) % step === 0 || i === 0) {
    ctx.fillStyle = hot ? '#fff' : '#bbb'; ctx.font = '10px system-ui, sans-serif';
    ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
    ctx.fillText(String(i + 1), X + cell / 2, offY / 2);
  }
}
function labelRow(ctx, i, hot) {
  const Y = offY + i * cell;
  ctx.fillStyle = hot ? HL : LBL_BG; ctx.fillRect(0, Y, offX, cell);
  if ((i + 1) % step === 0 || i === 0) {
    ctx.fillStyle = hot ? '#fff' : '#bbb'; ctx.font = '10px system-ui, sans-serif';
    ctx.textAlign = 'right'; ctx.textBaseline = 'middle';
    ctx.fillText(String(i + 1), offX - 4, Y + cell / 2);
  }
}
function drawCell(x, y) {
  const X = offX + x * cell, Y = offY + y * cell, v = px[y * w + x];
  bctx.fillStyle = v < 0 ? (((x + y) & 1) ? CHK2 : CHK1) : PAL[v];
  bctx.fillRect(X, Y, cell, cell);
  if (opt.grid) {
    bctx.fillStyle = GRID;
    bctx.fillRect(X + cell - 1, Y, 1, cell);
    bctx.fillRect(X, Y + cell - 1, cell, 1);
    if (x === 0) bctx.fillRect(X, Y, 1, cell);
    if (y === 0) bctx.fillRect(X, Y, cell, 1);
  }
}
function drawBase() {
  bctx.clearRect(0, 0, cw, ch);
  for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) drawCell(x, y);
  if (opt.labels) {
    bctx.fillStyle = LBL_BG; bctx.fillRect(0, 0, offX, offY);
    for (let i = 0; i < w; i++) labelCol(bctx, i, false);
    for (let i = 0; i < h; i++) labelRow(bctx, i, false);
  }
}
function drawOver() {
  setCodeHot(hy);
  octx.clearRect(0, 0, cw, ch);
  if (!opt.hl || hx < 0 || hy < 0) return;
  octx.fillStyle = HL;
  octx.fillRect(offX, offY + hy * cell, w * cell, 2);                   // row: top + bottom edges
  octx.fillRect(offX, offY + (hy + 1) * cell - 2, w * cell, 2);
  octx.fillRect(offX + hx * cell, offY, 2, h * cell);                   // column: left + right edges
  octx.fillRect(offX + (hx + 1) * cell - 2, offY, 2, h * cell);
  if (opt.labels) { labelCol(octx, hx, true); labelRow(octx, hy, true); }
}
function layout() {
  cell = Math.max(5, Math.min(32, Math.floor(640 / Math.max(w, h))));
  offX = opt.labels ? LABEL_W : 0; offY = opt.labels ? LABEL_H : 0;
  step = labelStep();
  cw = offX + w * cell; ch = offY + h * cell;
  const dpr = window.devicePixelRatio || 1;
  for (const [c, ctx] of [[base, bctx], [over, octx]]) {
    c.width = Math.round(cw * dpr); c.height = Math.round(ch * dpr);
    c.style.width = cw + 'px'; c.style.height = ch + 'px';
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
  }
  wrap.style.width = cw + 'px'; wrap.style.height = ch + 'px';
  codeLines.style.maxHeight = Math.max(120, ch - 60) + 'px';
  $('#inW').value = w; $('#inH').value = h;
}
/* ---------- pixel coding panel ----------
   Shows either the game's code (loaded by id, canvas left blank) or - when the boss
   switches "Pixel coding" on - the live code of whatever is on the canvas. */
const codeEl = $('#coding'), codeLines = $('#codelines');
let rowEls = [], dirtyRows = new Set(), codeRaf = 0, hotEl = null;
const codingOn = () => !!game || opt.coding;
function parseCode(text) {                                             // "3a 5- 24f\n..." -> [[[3,0],[5,-1],[24,5]], ...]
  const rows = [];
  if (!text) return rows;
  for (const line of String(text).split('\n')) {
    const runs = [];
    for (const t of line.split(' ')) {
      const m = /^(\d+)([a-y-])$/.exec(t);
      if (m) runs.push([+m[1], m[2] === '-' ? -1 : m[2].charCodeAt(0) - 97]);
    }
    rows.push(runs);
  }
  return rows;
}
function setCodeHot(y) {                                               // highlight the code line of the hovered row
  let el = null;
  if (opt.hl && codingOn() && y >= 0 && rowEls[y] && !rowEls[y].hidden) el = rowEls[y];
  if (el === hotEl) return;
  if (hotEl) hotEl.classList.remove('hot');
  hotEl = el;
  if (!el) return;
  el.classList.add('hot');
  const top = el.offsetTop - codeLines.offsetTop, bottom = top + el.offsetHeight;   // keep it visible inside the panel
  if (top < codeLines.scrollTop) codeLines.scrollTop = top;
  else if (bottom > codeLines.scrollTop + codeLines.clientHeight) codeLines.scrollTop = bottom - codeLines.clientHeight;
}
function runsHTML(runs) {
  let html = '';
  for (const [n, v] of runs) html += '<span class="run"><b>' + n + '</b><i data-c="' + v + '"' + (v < 0 ? ' class="nc"' : ' style="background:' + PAL[v] + '"') + '></i></span>';
  return html;
}
function liveRuns(y) {
  const runs = [], o = y * w;
  for (let x = 0; x < w;) {
    const v = px[o + x];
    let n = 1;
    while (x + n < w && px[o + x + n] === v) n++;
    runs.push([n, v]); x += n;
  }
  return runs;
}
const rowHTML = y => '<span class="cn">' + (y + 1) + '</span>' + runsHTML(game ? game.rows[y] : liveRuns(y));
function lastColouredRow() {
  for (let y = h - 1; y >= 0; y--) {
    const o = y * w;
    for (let x = 0; x < w; x++) if (px[o + x] >= 0) return y;
  }
  return -1;
}
function showRows() {                                                  // live mode: trailing blank rows are not part of the code
  if (game) return;
  const last = lastColouredRow();
  for (let y = 0; y < rowEls.length; y++) rowEls[y].hidden = y > last;
}
function buildCoding() {
  hideTip();
  dirtyRows.clear();
  hotEl = null;
  codeLines.textContent = '';
  rowEls = [];
  const frag = document.createDocumentFragment(), n = game ? game.rows.length : h;
  for (let y = 0; y < n; y++) {
    const d = document.createElement('div');
    d.className = 'cl';
    d.innerHTML = rowHTML(y);
    rowEls.push(d); frag.appendChild(d);
  }
  codeLines.appendChild(frag);
  showRows();
  setCodeHot(hy);
}
function updateCoding() {
  codeRaf = 0;
  hideTip();
  if (game || !opt.coding) return;
  for (const y of dirtyRows) if (rowEls[y]) rowEls[y].innerHTML = rowHTML(y);
  dirtyRows.clear();
  showRows();
  setCodeHot(hy);
}
function touchRow(y) {
  if (game || !opt.coding) return;
  dirtyRows.add(y);
  if (!codeRaf) codeRaf = requestAnimationFrame(updateCoding);
}
function showCoding() {
  codeEl.hidden = !codingOn();
  if (!codingOn()) { setCodeHot(-1); return; }
  $('#codeTitle').textContent = game ? 'Code to replicate' : 'Pixel coding';
  $('#codeHint').textContent = game
    ? 'Each line is a row, left to right: pixel count + colour. Rows below the last line are blank.'
    : 'Each line is a row: pixel count + colour, left to right. Blank rows at the bottom are left out.';
  buildCoding();
}

/* ---------- progress gauge ----------
   0% on the blank canvas, 100% only when every pixel matches the game's code.
   Pixels that are blank in the code count as correct while they stay blank. */
let target = null, match = 0, baseMatch = 0;
function buildTarget() {
  target = null;
  if (game && w === game.w && h === game.h) {
    target = new Int8Array(w * h).fill(-1);
    game.rows.forEach((runs, y) => {
      let x = 0;
      for (const [n, v] of runs) { for (let k = 0; k < n && x < w; k++, x++) target[y * w + x] = v; }
    });
    baseMatch = 0; match = 0;
    for (let i = 0; i < target.length; i++) { if (target[i] === -1) baseMatch++; if (px[i] === target[i]) match++; }
  }
  renderGauge();
}
function renderGauge() {
  const box = $('#gauge');
  box.hidden = !game;
  if (!game) return;
  let pct = 0;
  if (target) {
    const denom = w * h - baseMatch;
    pct = denom > 0 ? Math.max(0, Math.floor((match - baseMatch) / denom * 100)) : (match === w * h ? 100 : 0);
  }
  $('#gfill').style.width = pct + '%';
  $('#gtext').textContent = pct + '%';
  box.classList.toggle('done', !!target && pct === 100);
  $('#gnote').textContent = !target ? 'Set the resolution to ' + game.w + '×' + game.h + ' to match the code.'
                          : pct === 100 ? 'Complete – every pixel matches the code!' : '';
}

/* half-size preview of the picture to copy (only while a code is loaded and the boss has switched it on) */
function drawPreview() {
  const box = $('#pvbox');
  box.hidden = !(opt.preview && game);
  if (box.hidden) return;
  const cv = $('#pv');
  const { ctx } = thumbCanvas(cv, game.w, game.h, 1);                 // 1 canvas pixel per picture pixel, scaled by CSS
  game.rows.forEach((runs, y) => {
    let x = 0;
    for (const [n, v] of runs) { if (v >= 0) { ctx.fillStyle = PAL[v]; ctx.fillRect(x, y, n, 1); } x += n; }
  });
  cv.style.width = (game.w * cell / 2) + 'px';
  cv.style.height = (game.h * cell / 2) + 'px';
}
function fullRender() { layout(); drawBase(); drawOver(); showCoding(); buildTarget(); drawPreview(); }

/* ---------- pen ---------- */
function paint(x, y) {
  const i = y * w + x, old = px[i];
  if (old === color) return;
  px[i] = color;
  drawCell(x, y);
  touchRow(y);
  if (target) { match += (color === target[i]) - (old === target[i]); renderGauge(); }
  markDirty();
}
function cellAt(e) {
  const r = base.getBoundingClientRect();
  const x = Math.floor((e.clientX - r.left - offX) / cell), y = Math.floor((e.clientY - r.top - offY) / cell);
  return (x >= 0 && x < w && y >= 0 && y < h) ? [x, y] : null;
}
function line(x0, y0, x1, y1) {                                        // Bresenham, so fast drags leave no gaps
  const dx = Math.abs(x1 - x0), dy = -Math.abs(y1 - y0), sx = x0 < x1 ? 1 : -1, sy = y0 < y1 ? 1 : -1;
  let err = dx + dy;
  for (;;) {
    paint(x0, y0);
    if (x0 === x1 && y0 === y1) break;
    const e2 = 2 * err;
    if (e2 >= dy) { err += dy; x0 += sx; }
    if (e2 <= dx) { err += dx; y0 += sy; }
  }
}
let drawing = false, last = null;
base.addEventListener('pointerdown', e => {
  if (e.button !== 0) return;
  const c = cellAt(e); if (!c) return;
  drawing = true; last = c;
  base.setPointerCapture(e.pointerId);
  paint(c[0], c[1]);
});
base.addEventListener('pointermove', e => {
  const c = cellAt(e);
  const nx = c ? c[0] : -1, ny = c ? c[1] : -1;
  if (nx !== hx || ny !== hy) { hx = nx; hy = ny; if (opt.hl) drawOver(); }
  if (drawing && c) { line(last[0], last[1], c[0], c[1]); last = c; }
});
const stop = () => { drawing = false; last = null; };
base.addEventListener('pointerup', stop);
base.addEventListener('pointercancel', stop);
base.addEventListener('pointerleave', () => { if (hx !== -1) { hx = hy = -1; drawOver(); } });

/* ---------- palette / options / resolution ---------- */
function showPen() {
  document.querySelectorAll('#palette .sw').forEach(b => b.classList.toggle('sel', +b.dataset.c === color));
  $('#penname').textContent = document.querySelector('#palette .sw.sel').dataset.name;
}
$('#palette').addEventListener('click', e => {
  const b = e.target.closest('.sw'); if (!b) return;
  color = +b.dataset.c; showPen(); markDirty();
});
function showToggles() {
  document.querySelectorAll('.btn.t').forEach(b => {
    const on = opt[b.dataset.t];
    b.classList.toggle('on', on); b.querySelector('b').textContent = on ? 'ON' : 'OFF';
  });
}
document.querySelectorAll('.btn.t').forEach(b => b.addEventListener('click', () => {
  const k = b.dataset.t; opt[k] = !opt[k];
  if (k === 'coding' && opt.coding) { game = null; renderGauge(); }    // live coding replaces the game's code
  showToggles();
  if (k === 'labels') { fullRender(); } else if (k === 'grid') { drawBase(); } else if (k === 'coding') { showCoding(); drawPreview(); } else if (k === 'preview') { drawPreview(); } else { drawOver(); }
  markDirty();
}));
$('#clear').addEventListener('click', () => { px.fill(-1); drawBase(); buildTarget(); if (opt.coding) buildCoding(); markDirty(); });
function applySize() {
  const clamp = v => Math.max(MIN, Math.min(MAX, parseInt(v, 10) || MIN));
  const nw = clamp($('#inW').value), nh = clamp($('#inH').value);
  const np = new Int8Array(nw * nh).fill(-1);
  for (let y = 0; y < Math.min(nh, h); y++) for (let x = 0; x < Math.min(nw, w); x++) np[y * nw + x] = px[y * w + x];
  w = nw; h = nh; px = np; hx = hy = -1;
  fullRender(); markDirty();
}
$('#apply').addEventListener('click', applySize);
['#inW', '#inH'].forEach(s => $(s).addEventListener('keydown', e => { if (e.key === 'Enter') applySize(); }));

/* ---------- image -> pixel grid (used by the boss "Upload image") ----------
   Works on printed-style grids (thin dark lines, optional frame/labels/legend) and on
   small clean pixel images. White, transparent and empty cells become White (palette index 4,
   never "no colour"); every other colour is mapped to the closest palette colour, giving each
   distinct source colour its own palette entry whenever possible. */
const LINE_DARK = 120, LINE_MAX = 150, LINE_SAT = 45, WHITE_MIN = 232, WHITE = 4, MAX_MEGAPIXELS = 40e6;
const PAL_RGB = PAL.map(h => [1, 3, 5].map(i => parseInt(h.slice(i, i + 2), 16)));
function rgb2lab(r, g, b) {
  const f = c => { c /= 255; return c <= 0.04045 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4); };
  const R = f(r), G = f(g), B = f(b);
  const X = (0.4124 * R + 0.3576 * G + 0.1805 * B) / 0.95047, Y = 0.2126 * R + 0.7152 * G + 0.0722 * B,
        Z = (0.0193 * R + 0.1192 * G + 0.9505 * B) / 1.08883;
  const t = v => v > 0.008856 ? Math.cbrt(v) : 7.787 * v + 16 / 116;
  const fx = t(X), fy = t(Y), fz = t(Z);
  return [116 * fy - 16, 500 * (fx - fy), 200 * (fy - fz)];
}
const PAL_LAB = PAL_RGB.map(c => rgb2lab(c[0], c[1], c[2]));

/* longest run of "line" pixels in the 3-px band around position c (a column if vertical, else a row) */
function runExtent(line, W, H, c, vertical) {
  const len = vertical ? H : W, across = vertical ? W : H;
  let bestA = 0, bestB = -1, a = -1, last = -1;
  for (let t = 0; t < len; t++) {
    let hit = false;
    for (let o = -1; o <= 1 && !hit; o++) {
      const k = c + o;
      if (k >= 0 && k < across && line[vertical ? t * W + k : k * W + t]) hit = true;
    }
    if (hit) { if (a < 0) a = t; last = t; }
    else if (a >= 0 && t - last > 3) { if (last - a > bestB - bestA) { bestA = a; bestB = last; } a = -1; }
  }
  if (a >= 0 && last - a > bestB - bestA) { bestA = a; bestB = last; }
  return [bestA, bestB];
}

/* the set of grid lines on one axis: lines of the same extent, ignoring frames, headers and text */
function findLines(cnt, line, W, H, vertical) {
  let max = 0;
  for (let i = 0; i < cnt.length; i++) if (cnt[i] > max) max = cnt[i];
  if (max < 8) return null;
  const tol = Math.max(4, Math.round(0.01 * Math.max(W, H)));
  for (const frac of [0.55, 0.3, 0.15]) {
    const thr = Math.max(8, frac * max), cands = [];
    for (let i = 0; i < cnt.length;) {
      if (cnt[i] < thr) { i++; continue; }
      let j = i, sw = 0, s = 0;
      while (j < cnt.length && cnt[j] >= thr) { sw += cnt[j]; s += cnt[j] * j; j++; }
      if (j - i <= 8) { const c = s / sw; cands.push({ c, ext: runExtent(line, W, H, Math.round(c), vertical) }); }
      i = j;
    }
    let best = null, modal = null;
    for (const a of cands) {
      const grp = cands.filter(b => Math.abs(a.ext[0] - b.ext[0]) <= tol && Math.abs(a.ext[1] - b.ext[1]) <= tol);
      if (!best || grp.length > best.length || (grp.length === best.length && a.ext[1] - a.ext[0] > best.span)) {
        best = grp; best.span = a.ext[1] - a.ext[0]; modal = a.ext;
      }
    }
    if (best && best.length >= 4) {
      // also take lines that cover the grid and end where it ends on one side (e.g. a line that continues into a label column)
      const grp = cands.filter(b => b.ext[0] <= modal[0] + tol && b.ext[1] >= modal[1] - tol &&
                                    (Math.abs(b.ext[0] - modal[0]) <= tol || Math.abs(b.ext[1] - modal[1]) <= tol));
      if (grp.length >= 5) return grp.sort((p, q) => p.c - q.c).map(g => g.c);
    }
  }
  return null;
}

/* evenly spaced lattice through the lines (tolerates a missed or extra line) */
function lattice(cs) {
  const gaps = [];
  for (let i = 1; i < cs.length; i++) gaps.push(cs[i] - cs[i - 1]);
  gaps.sort((a, b) => a - b);
  const step0 = gaps[gaps.length >> 1], first = cs[0], last = cs[cs.length - 1];
  const n = Math.round((last - first) / step0);
  if (n < 4) return null;
  const step = (last - first) / n;
  for (const c of cs) if (Math.abs(c - (first + Math.round((c - first) / step) * step)) > 0.2 * step) return null;
  return { first, step, n };
}

function median(a) { a.sort((x, y) => x - y); return a[a.length >> 1]; }

/* give each distinct source colour its own palette colour, minimising total colour distance */
function assignPalette(centres) {
  const cand = [];
  for (let j = 0; j < PAL.length; j++) if (j !== WHITE) cand.push(j);            // white is kept for the white cells
  const labs = centres.map(c => rgb2lab(c[0], c[1], c[2]));
  const cost = (i, j) => { const a = labs[i], b = PAL_LAB[j]; return (a[0] - b[0]) ** 2 + (a[1] - b[1]) ** 2 + (a[2] - b[2]) ** 2; };
  const k = centres.length;
  if (k > cand.length) {                                                         // photo-like: plain nearest colour
    return labs.map((_, i) => cand.reduce((best, j) => cost(i, j) < cost(i, best) ? j : best, cand[0]));
  }
  const pairs = [];
  for (let i = 0; i < k; i++) for (const j of cand) pairs.push([cost(i, j), i, j]);
  pairs.sort((a, b) => a[0] - b[0]);
  const asg = new Array(k).fill(-1), used = new Set();
  for (const [, i, j] of pairs) if (asg[i] < 0 && !used.has(j)) { asg[i] = j; used.add(j); }
  for (let pass = 0, improved = true; improved && pass < 50; pass++) {
    improved = false;
    for (let i = 0; i < k; i++) for (const j of cand) {
      if (j === asg[i]) continue;
      const owner = asg.indexOf(j), old = asg[i];
      if (owner < 0) { if (cost(i, j) < cost(i, old) - 1e-9) { asg[i] = j; improved = true; } }
      else if (cost(i, j) + cost(owner, old) < cost(i, old) + cost(owner, j) - 1e-9) { asg[owner] = old; asg[i] = j; improved = true; }
    }
  }
  return asg;
}

/* cellRGB: array of [r,g,b] (or null = empty) -> Int8Array of palette indices; white and empty become White */
function toPalette(cellRGB) {
  const centres = [], counts = [], which = new Int32Array(cellRGB.length).fill(-1);   // -1 = white / empty
  cellRGB.forEach((c, idx) => {
    if (!c || (c[0] >= WHITE_MIN && c[1] >= WHITE_MIN && c[2] >= WHITE_MIN)) return;
    let best = -1, bd = 2500;                                                    // merge shades closer than 50 (JPEG noise)
    for (let i = 0; i < centres.length; i++) {
      const d = (c[0] - centres[i][0]) ** 2 + (c[1] - centres[i][1]) ** 2 + (c[2] - centres[i][2]) ** 2;
      if (d < bd) { bd = d; best = i; }
    }
    if (best < 0) { centres.push(c.slice()); counts.push(1); best = centres.length - 1; }
    else { const n = ++counts[best]; for (let q = 0; q < 3; q++) centres[best][q] += (c[q] - centres[best][q]) / n; }
    which[idx] = best;
  });
  const asg = centres.length ? assignPalette(centres) : [];
  const out = new Int8Array(cellRGB.length);
  for (let i = 0; i < out.length; i++) out[i] = which[i] < 0 ? WHITE : asg[which[i]];
  return { px: out, colours: centres.length };
}

/* data: RGBA bytes (modified: transparency is flattened onto white). Returns {w, h, px, mode, colours} or throws. */
function convertImage(data, W, H) {
  if (W * H > MAX_MEGAPIXELS) throw new Error('That image is too large (over 40 megapixels).');
  const n = W * H, line = new Uint8Array(n);
  for (let i = 0, p = 0; i < n; i++, p += 4) {
    let r = data[p], g = data[p + 1], b = data[p + 2];
    const a = data[p + 3];
    if (a < 255) {
      r = (r * a + 255 * (255 - a)) / 255; g = (g * a + 255 * (255 - a)) / 255; b = (b * a + 255 * (255 - a)) / 255;
      data[p] = r; data[p + 1] = g; data[p + 2] = b; data[p + 3] = 255;
    }
    const mx = Math.max(r, g, b), mn = Math.min(r, g, b);
    line[i] = (mx < LINE_DARK || (mx < LINE_MAX && mx - mn < LINE_SAT)) ? 1 : 0;   // dark (or dark grey): a drawn line or a black cell
  }
  const colCnt = new Int32Array(W), rowCnt = new Int32Array(H);
  for (let y = 0; y < H; y++) for (let x = 0; x < W; x++) if (line[y * W + x]) { colCnt[x]++; rowCnt[y]++; }
  const vs = findLines(colCnt, line, W, H, true), hs = findLines(rowCnt, line, W, H, false);
  const vl = vs && lattice(vs), hl = hs && lattice(hs);

  if (vl && hl) {                                                                 // ---- drawn grid ----
    if (vl.n > 100 || hl.n > 100) throw new Error('The grid is ' + vl.n + '×' + hl.n + ' cells; the maximum is 100×100.');
    const cells = [];
    for (let cy = 0; cy < hl.n; cy++) for (let cx = 0; cx < vl.n; cx++) {
      const xa = Math.floor(vl.first + (cx + 0.3) * vl.step), xb = Math.max(xa + 1, Math.ceil(vl.first + (cx + 0.7) * vl.step));
      const ya = Math.floor(hl.first + (cy + 0.3) * hl.step), yb = Math.max(ya + 1, Math.ceil(hl.first + (cy + 0.7) * hl.step));
      const sx = Math.max(1, Math.floor((xb - xa) / 12)), sy = Math.max(1, Math.floor((yb - ya) / 12));
      const R = [], G = [], B = [];
      for (let y = ya; y < yb; y += sy) for (let x = xa; x < xb; x += sx) {
        if (x < 0 || y < 0 || x >= W || y >= H) continue;
        const p = (y * W + x) * 4; R.push(data[p]); G.push(data[p + 1]); B.push(data[p + 2]);
      }
      cells.push(R.length ? [median(R), median(G), median(B)] : null);
    }
    const r = toPalette(cells);
    return { w: vl.n, h: hl.n, px: r.px, mode: 'grid', colours: r.colours };
  }

  if (W <= 100 && H <= 100) {                                                     // ---- clean pixel image: 1 pixel = 1 cell ----
    const cells = [];
    for (let i = 0, p = 0; i < n; i++, p += 4) cells.push([data[p], data[p + 1], data[p + 2]]);
    const r = toPalette(cells);
    const w = Math.max(4, W), h = Math.max(4, H), px = new Int8Array(w * h).fill(WHITE);   // padding to the 4×4 minimum is white too
    for (let y = 0; y < H; y++) for (let x = 0; x < W; x++) px[y * w + x] = r.px[y * W + x];
    return { w, h, px, mode: 'pixels', colours: r.colours };
  }
  throw new Error('No grid found. Use an image with visible grid lines, or a pixel image of at most 100×100 pixels.');
}
/* ---------- end image converter ---------- */

/* ---------- colour names on hover (palette swatches and pixel-code squares) ---------- */
const tip = $('#tip');
function hideTip() { tip.hidden = true; }
function showTip(el, text) {
  tip.textContent = text;
  tip.hidden = false;
  const r = el.getBoundingClientRect(), tw = tip.offsetWidth, th = tip.offsetHeight;
  const x = Math.max(4, Math.min(innerWidth - tw - 4, r.left + r.width / 2 - tw / 2));
  let y = r.top - th - 8;                                              // above the square, or below if there is no room
  if (y < 4) y = r.bottom + 8;
  tip.style.left = x + 'px'; tip.style.top = y + 'px';
}
function tipFor(e) {
  const el = e.target instanceof Element ? e.target.closest('#palette .sw, #codelines .run i') : null;
  if (!el) return hideTip();
  if (el.dataset.tip) return showTip(el, el.dataset.tip);                 // palette swatch
  const c = +el.dataset.c;                                                // pixel-code square
  showTip(el, c < 0 ? 'No colour' : NAMES[c]);
}
document.addEventListener('mouseover', tipFor);
document.addEventListener('focusin', tipFor);
document.addEventListener('focusout', hideTip);
document.addEventListener('mouseout', e => { if (!e.relatedTarget) hideTip(); });
document.addEventListener('scroll', hideTip, true);

/* ---------- boss: unlock / lock / save ---------- */
const JSON_HDR = { 'Content-Type': 'application/json' };
function say(el, text, cls) { el.textContent = text; el.className = 'msg' + (cls ? ' ' + cls : ''); }
function setBoss(on) {
  $('#bossLocked').hidden = on;
  $('#bossOpen').hidden = !on;
  say($('#lockMsg'), ''); say($('#saveMsg'), ''); say($('#upMsg'), '');
  if (!on) { closeGallery(); closeSketch(); }
  if (!on) $('#bossCode').value = '';
}
async function unlock() {
  const code = $('#bossCode').value;
  if (!code) return;
  say($('#lockMsg'), 'Checking…');
  try {
    const r = await fetch('?api=auth', { method: 'POST', headers: JSON_HDR, credentials: 'same-origin', body: JSON.stringify({ code }) });
    if (r.ok) setBoss(true);
    else say($('#lockMsg'), r.status === 429 ? 'Too many attempts – wait a minute.' : 'Wrong code.', 'err');
  } catch (e) { say($('#lockMsg'), 'Could not reach the server.', 'err'); }
}
$('#unlock').addEventListener('click', unlock);
$('#bossCode').addEventListener('keydown', e => { if (e.key === 'Enter') unlock(); });

$('#lock').addEventListener('click', async () => {
  clearTimeout(timer); dirty = false;
  try {                                                                // final state goes up with the lock request
    const r = await fetch('?api=save', { method: 'POST', headers: JSON_HDR, credentials: 'same-origin', body: payload(true) });
    if (!r.ok) throw new Error(r.status);
    setStatus('Saved');
    setBoss(false);
  } catch (e) { dirty = true; say($('#saveMsg'), 'Could not lock – try again.', 'err'); }
});

$('#save').addEventListener('click', async () => {
  const btn = $('#save');
  clearTimeout(timer); dirty = false;
  btn.disabled = true; say($('#saveMsg'), 'Saving…');
  try {
    const r = await fetch('?api=boss-save', { method: 'POST', headers: JSON_HDR, credentials: 'same-origin', body: payload() });
    const j = await r.json().catch(() => null);
    if (r.ok && j && j.ok) {
      const m = $('#saveMsg');
      m.className = 'msg ok'; m.textContent = 'Saved. ID: ';
      const b = document.createElement('b'); b.textContent = String(j.id); m.appendChild(b);
      setStatus('Saved');
    } else if (r.status === 403) {
      setBoss(false); say($('#lockMsg'), 'Session expired – enter the boss code again.', 'err');
    } else {
      dirty = true; say($('#saveMsg'), j && j.error === 'database' ? 'Save failed (database error).' : 'Save failed.', 'err');
    }
  } catch (e) { dirty = true; say($('#saveMsg'), 'Could not reach the server.', 'err'); }
  btn.disabled = false;
});

/* ---------- load a code (the "game") ---------- */
async function loadCode() {
  const msg = $('#gameMsg'), btn = $('#loadCode');
  const raw = $('#gameCode').value.replace(/\D/g, '');
  if (raw.length === 8) return restoreWork(+raw);
  if (raw.length !== 6) { say(msg, 'Enter a 6-digit picture code or an 8-digit saved-work code.', 'err'); return; }
  btn.disabled = true; say(msg, 'Loading…');
  try {
    const r = await fetch('?api=load', { method: 'POST', headers: JSON_HDR, credentials: 'same-origin', body: JSON.stringify({ id: +raw }) });
    const j = await r.json().catch(() => null);
    if (r.ok && j && j.ok) {
      clearTimeout(timer); dirty = false;                              // the server already holds the blank canvas
      w = j.w; h = j.h; px = new Int8Array(w * h).fill(-1);
      game = { id: j.id, rows: parseCode(j.code), w: j.w, h: j.h };
      workCode = null; showMyCode();                                   // a new picture gets its own saved-work code
      opt.coding = false; hx = hy = -1;
      showToggles(); fullRender(); setStatus('Saved');
      $('#gameCode').value = '';
      say(msg, 'Code ' + j.id + ' loaded. Recreate it on the blank canvas.', 'ok');
    } else if (r.status === 404) {
      say(msg, 'No picture with that code.', 'err');
    } else if (r.status === 429) {
      say(msg, 'Too many wrong codes – wait a minute.', 'err');
    } else {
      say(msg, 'Could not load that code.', 'err');
    }
  } catch (e) { say(msg, 'Could not reach the server.', 'err'); }
  btn.disabled = false;
}
function decodePx(str) {
  const a = new Int8Array(str.length);
  for (let i = 0; i < a.length; i++) a[i] = str[i] === '-' ? -1 : str.charCodeAt(i) - 97;
  return a;
}
function showMyCode() {
  $('#myCode').hidden = !workCode;
  $('#myCodeNum').textContent = workCode ? String(workCode) : '';
}
async function restoreWork(code) {
  const msg = $('#gameMsg'), btn = $('#loadCode');
  btn.disabled = true; say(msg, 'Restoring…');
  try {
    const r = await fetch('?api=restore', { method: 'POST', headers: JSON_HDR, credentials: 'same-origin', body: JSON.stringify({ code }) });
    const j = await r.json().catch(() => null);
    if (r.ok && j && j.ok) {
      clearTimeout(timer); dirty = false;                              // the server already holds this state
      w = j.w; h = j.h; px = decodePx(j.px); color = j.color === null ? -1 : j.color;
      game = j.game ? { id: j.game.id, rows: parseCode(j.game.code), w: j.game.w, h: j.game.h } : null;
      opt.coding = !!j.coding; workCode = j.code; hx = hy = -1;
      showToggles(); showPen(); fullRender(); showMyCode(); setStatus('Saved');
      $('#gameCode').value = '';
      say(msg, 'Welcome back – your work has been restored.', 'ok');
    } else if (r.status === 404) {
      say(msg, 'No saved work with that code.', 'err');
    } else if (r.status === 429) {
      say(msg, 'Too many wrong codes – wait a minute.', 'err');
    } else {
      say(msg, 'Could not restore that work.', 'err');
    }
  } catch (e) { say(msg, 'Could not reach the server.', 'err'); }
  btn.disabled = false;
}
async function saveMyWork() {
  const btn = $('#saveWork'), msg = $('#workMsg');
  btn.disabled = true; say(msg, 'Saving…');
  try {
    const r = await fetch('?api=work-save', { method: 'POST', headers: JSON_HDR, credentials: 'same-origin', body: payload() });
    const j = await r.json().catch(() => null);
    if (r.ok && j && j.ok) { workCode = j.code; showMyCode(); say(msg, 'Saved.', 'ok'); }
    else say(msg, j && j.error === 'database' ? 'Could not save (database error).' : 'Could not save.', 'err');
  } catch (e) { say(msg, 'Could not reach the server.', 'err'); }
  btn.disabled = false;
}
$('#saveWork').addEventListener('click', saveMyWork);
$('#loadCode').addEventListener('click', loadCode);
$('#gameCode').addEventListener('keydown', e => { if (e.key === 'Enter') loadCode(); });

/* ---------- "New": start again with an empty canvas (asks first, in our own overlay) ---------- */
const newDlg = $('#newDlg');
let ndResolve = null;
function renderNewDlg() {                                              // highlights the saved code, or warns that there is none
  $('#ndCode').hidden = !workCode;
  $('#ndWarn').hidden = !!workCode;
  $('#ndCodeNum').textContent = workCode ? String(workCode) : '';
  $('#ndWarnText').textContent = 'You have not saved this work, so you cannot get it back.';
}
function askNew() {                                                    // resolves true = delete everything, false = keep drawing
  return new Promise(resolve => {
    ndResolve = resolve;
    renderNewDlg();
    newDlg.hidden = false;
    $('#ndCancel').focus();                                            // the safe answer is the default
  });
}
function answerNew(ok) {
  if (!ndResolve) return;
  newDlg.hidden = true;
  const done = ndResolve;
  ndResolve = null;
  done(ok);
}
$('#ndCancel').addEventListener('click', () => answerNew(false));
$('#ndOk').addEventListener('click', () => answerNew(true));
newDlg.addEventListener('click', e => { if (e.target === newDlg) answerNew(false); });
$('#ndSave').addEventListener('click', async () => {                   // save first, then show the new code right here
  const btn = $('#ndSave');
  btn.disabled = true;
  await saveMyWork();
  renderNewDlg();
  if (!workCode) $('#ndWarnText').textContent = 'Sorry, saving did not work. Please try again.';
  btn.disabled = false;
});
async function newPicture() {
  if (!(await askNew())) return;
  const btn = $('#newBtn');
  btn.disabled = true;
  try {
    const r = await fetch('?api=new', { method: 'POST', headers: JSON_HDR, credentials: 'same-origin', body: '{}' });
    if (!r.ok) throw new Error(r.status);
    clearTimeout(timer); dirty = false;                                // the server already holds the empty canvas
    px.fill(-1); game = null; workCode = null; hx = hy = -1;
    say($('#gameMsg'), ''); say($('#workMsg'), '');
    showMyCode(); fullRender(); setStatus('Saved');
  } catch (e) { setStatus('Could not start a new picture', 'err'); }
  btn.disabled = false;
}
$('#newBtn').addEventListener('click', newPicture);

/* ---------- boss: upload an image onto the canvas (then Save stores it) ---------- */
function loadImageFile(file) {
  return new Promise((resolve, reject) => {
    const url = URL.createObjectURL(file), im = new Image();
    im.onload = () => { URL.revokeObjectURL(url); resolve(im); };
    im.onerror = () => { URL.revokeObjectURL(url); reject(new Error('The browser could not read that file as an image.')); };
    im.src = url;
  });
}
async function uploadImage(file) {
  const msg = $('#upMsg');
  say(msg, 'Reading image…');
  try {
    const im = await loadImageFile(file);
    const W = im.naturalWidth, H = im.naturalHeight;
    if (!W || !H) throw new Error('That image has no size.');
    if (W * H > MAX_MEGAPIXELS) throw new Error('That image is too large (over 40 megapixels).');
    const c = document.createElement('canvas');
    c.width = W; c.height = H;
    const cx = c.getContext('2d', { willReadFrequently: true });
    cx.drawImage(im, 0, 0);
    const r = convertImage(cx.getImageData(0, 0, W, H).data, W, H);
    w = r.w; h = r.h; px = r.px; hx = hy = -1;
    game = null;                                                       // an uploaded image replaces any loaded game code
    workCode = null; showMyCode();
    fetch('?api=newwork', { method: 'POST', headers: JSON_HDR, credentials: 'same-origin', body: '{}' }).catch(() => {});
    fullRender(); markDirty();
    say(msg, 'Loaded ' + w + '×' + h + ' with ' + r.colours + ' colour' + (r.colours === 1 ? '' : 's') +
             '. Check it, fix anything with the pen, then press Save.', 'ok');
  } catch (e) { say(msg, e.message || 'Could not convert that image.', 'err'); }
}
$('#imgFile').addEventListener('change', e => { const f = e.target.files[0]; e.target.value = ''; if (f) uploadImage(f); });

/* ---------- boss: gallery of the pictures stored in the database ---------- */
const galleryEl = $('#gallery'), gGrid = $('#ggrid'), gMsg = $('#gmsg'), gTitle = $('#gtitle');
let galleryTotal = 0;
function closeGallery() { galleryEl.hidden = true; gGrid.textContent = ''; }
function thumbCanvas(cv, w, h, scale) {                                // sizes the canvas and fills it with the checkerboard
  const s = scale || Math.max(1, Math.floor(110 / Math.max(w, h)));    // whole-number zoom, at most ~110 px
  cv.width = w * s; cv.height = h * s;
  const ctx = cv.getContext('2d');
  const tile = document.createElement('canvas');
  tile.width = tile.height = 2 * s;
  const t = tile.getContext('2d');
  t.fillStyle = CHK1; t.fillRect(0, 0, 2 * s, 2 * s);
  t.fillStyle = CHK2; t.fillRect(s, 0, s, s); t.fillRect(0, s, s, s);
  ctx.fillStyle = ctx.createPattern(tile, 'repeat');
  ctx.fillRect(0, 0, cv.width, cv.height);
  return { ctx, s };
}
function drawThumb(cv, rec) {                                          // from a run-length pixel code
  const { ctx, s } = thumbCanvas(cv, rec.w, rec.h);
  parseCode(rec.code).forEach((runs, y) => {
    let x = 0;
    for (const [n, v] of runs) { if (v >= 0) { ctx.fillStyle = PAL[v]; ctx.fillRect(x * s, y * s, n * s, s); } x += n; }
  });
}
function drawWorkThumb(cv, rec) {                                      // from a saved canvas (one character per pixel)
  const { ctx, s } = thumbCanvas(cv, rec.w, rec.h);
  for (let y = 0; y < rec.h; y++) {
    for (let x = 0; x < rec.w;) {
      const ch = rec.px[y * rec.w + x];
      let n = 1;
      while (x + n < rec.w && rec.px[y * rec.w + x + n] === ch) n++;
      if (ch !== '-') { ctx.fillStyle = PAL[ch.charCodeAt(0) - 97]; ctx.fillRect(x * s, y * s, n * s, s); }
      x += n;
    }
  }
}
function galleryTitle() {
  const shown = gGrid.children.length;
  gTitle.textContent = 'Gallery – ' + (galleryTotal > shown ? 'newest ' + shown + ' of ' + galleryTotal : shown) +
                       (galleryTotal === 1 ? ' picture' : ' pictures');
}
function galleryCard(rec) {
  const card = document.createElement('div');
  card.className = 'gcard';
  const del = document.createElement('button');
  del.type = 'button'; del.className = 'gdel'; del.textContent = '🗑';
  del.title = 'Delete from the database'; del.setAttribute('aria-label', 'Delete picture ' + rec.id);
  del.addEventListener('click', () => deleteImage(rec.id, card, del));
  const cv = document.createElement('canvas');
  cv.className = 'gthumb'; drawThumb(cv, rec);
  const id = document.createElement('div');
  id.className = 'gid'; id.textContent = String(rec.id);
  const meta = document.createElement('div');
  meta.className = 'gmeta'; meta.textContent = rec.w + '×' + rec.h + (rec.created ? ' · ' + rec.created.slice(0, 10) : '');
  const det = document.createElement('details'), sum = document.createElement('summary'), pre = document.createElement('pre');
  sum.textContent = 'Pixel code'; pre.textContent = rec.code || '(blank picture)';
  det.append(sum, pre);
  card.append(del, cv, id, meta, det);
  return card;
}
async function openGallery() {
  galleryEl.hidden = false; gGrid.textContent = ''; gTitle.textContent = 'Gallery';
  say(gMsg, 'Loading…');
  try {
    const r = await fetch('?api=gallery', { method: 'POST', headers: JSON_HDR, credentials: 'same-origin', body: '{}' });
    const j = await r.json().catch(() => null);
    if (r.ok && j && j.ok) {
      galleryTotal = j.total;
      for (const rec of j.items) gGrid.appendChild(galleryCard(rec));
      galleryTitle();
      say(gMsg, j.items.length ? '' : 'The database has no pictures yet.');
    } else if (r.status === 403) {
      setBoss(false); say($('#lockMsg'), 'Session expired – enter the boss code again.', 'err');
    } else {
      say(gMsg, j && j.error === 'database' ? 'Could not load the gallery (database error).' : 'Could not load the gallery.', 'err');
    }
  } catch (e) { say(gMsg, 'Could not reach the server.', 'err'); }
}
async function deleteImage(id, card, btn) {
  if (!confirm('Delete picture ' + id + ' from the database? This cannot be undone.')) return;
  btn.disabled = true;
  try {
    const r = await fetch('?api=delete', { method: 'POST', headers: JSON_HDR, credentials: 'same-origin', body: JSON.stringify({ id }) });
    const j = await r.json().catch(() => null);
    if (r.ok && j && j.ok) {
      card.remove(); galleryTotal = Math.max(0, galleryTotal - 1); galleryTitle();
      say(gMsg, gGrid.children.length ? '' : 'The database has no pictures.');
      if (game && game.id === id) { game = null; fullRender(); markDirty(); }   // don't keep playing a deleted picture
      return;
    }
    if (r.status === 403) { setBoss(false); say($('#lockMsg'), 'Session expired – enter the boss code again.', 'err'); return; }
    say(gMsg, 'Could not delete picture ' + id + '.', 'err');
  } catch (e) { say(gMsg, 'Could not reach the server.', 'err'); }
  btn.disabled = false;
}
$('#openGallery').addEventListener('click', openGallery);
$('#gclose').addEventListener('click', closeGallery);
galleryEl.addEventListener('click', e => { if (e.target === galleryEl) closeGallery(); });
document.addEventListener('keydown', e => {
  if (e.key !== 'Escape') return;
  if (!galleryEl.hidden) closeGallery();
  if (!sketchEl.hidden) closeSketch();
  if (!newDlg.hidden) answerNew(false);
});

/* ---------- boss: "Sketchbook" – the work players have saved ---------- */
const sketchEl = $('#sketch'), sGrid = $('#sgrid'), sMsg = $('#smsg'), sTitle = $('#stitle');
let sketchTotal = 0;
function closeSketch() { sketchEl.hidden = true; sGrid.textContent = ''; }
function sketchTitle() {
  const shown = sGrid.children.length;
  sTitle.textContent = 'Sketchbook – ' + (sketchTotal > shown ? 'newest ' + shown + ' of ' + sketchTotal : shown) +
                       (sketchTotal === 1 ? ' saved work' : ' saved works');
  $('#sclear').disabled = sketchTotal === 0;
}
function sketchCard(rec) {
  const card = document.createElement('div');
  card.className = 'gcard';
  const del = document.createElement('button');
  del.type = 'button'; del.className = 'gdel'; del.textContent = '🗑';
  del.title = 'Delete this saved work'; del.setAttribute('aria-label', 'Delete saved work ' + rec.code);
  del.addEventListener('click', () => deleteSketch(rec.code, card, del));
  const cv = document.createElement('canvas');
  cv.className = 'gthumb'; drawWorkThumb(cv, rec);
  const id = document.createElement('div');
  id.className = 'gid'; id.textContent = String(rec.code);
  const what = document.createElement('div');
  what.className = 'gmeta';
  what.textContent = rec.picture ? 'Picture ' + rec.picture + (rec.pct === null ? '' : ' · ' + rec.pct + '%') : 'Freehand';
  const meta = document.createElement('div');
  meta.className = 'gmeta'; meta.textContent = rec.w + '×' + rec.h + (rec.updated ? ' · ' + rec.updated.slice(0, 16) : '');
  card.append(del, cv, id, what, meta);
  return card;
}
async function openSketch() {
  sketchEl.hidden = false; sGrid.textContent = ''; sTitle.textContent = 'Sketchbook'; $('#sclear').disabled = true;
  say(sMsg, 'Loading…');
  try {
    const r = await fetch('?api=sessions', { method: 'POST', headers: JSON_HDR, credentials: 'same-origin', body: '{}' });
    const j = await r.json().catch(() => null);
    if (r.ok && j && j.ok) {
      sketchTotal = j.total;
      for (const rec of j.items) sGrid.appendChild(sketchCard(rec));
      sketchTitle();
      say(sMsg, j.items.length ? '' : 'No one has saved any work yet.');
    } else if (r.status === 403) {
      setBoss(false); say($('#lockMsg'), 'Session expired – enter the boss code again.', 'err');
    } else {
      say(sMsg, j && j.error === 'database' ? 'Could not load the sketchbook (database error).' : 'Could not load the sketchbook.', 'err');
    }
  } catch (e) { say(sMsg, 'Could not reach the server.', 'err'); }
}
async function deleteSketch(code, card, btn) {
  if (!confirm('Delete saved work ' + code + '? The player will no longer be able to restore it.')) return;
  btn.disabled = true;
  try {
    const r = await fetch('?api=session-delete', { method: 'POST', headers: JSON_HDR, credentials: 'same-origin', body: JSON.stringify({ code }) });
    const j = await r.json().catch(() => null);
    if (r.ok && j && j.ok) {
      card.remove(); sketchTotal = Math.max(0, sketchTotal - 1); sketchTitle();
      say(sMsg, sGrid.children.length ? '' : 'No saved work.');
      return;
    }
    if (r.status === 403) { setBoss(false); say($('#lockMsg'), 'Session expired – enter the boss code again.', 'err'); return; }
    say(sMsg, 'Could not delete saved work ' + code + '.', 'err');
  } catch (e) { say(sMsg, 'Could not reach the server.', 'err'); }
  btn.disabled = false;
}
async function clearSketch() {
  if (!sketchTotal) return;
  if (!confirm('Delete ALL ' + sketchTotal + ' saved works? Players will no longer be able to restore any of them. This cannot be undone.')) return;
  const btn = $('#sclear');
  btn.disabled = true;
  try {
    const r = await fetch('?api=session-clear', { method: 'POST', headers: JSON_HDR, credentials: 'same-origin', body: '{}' });
    const j = await r.json().catch(() => null);
    if (r.ok && j && j.ok) {
      sGrid.textContent = ''; sketchTotal = 0; sketchTitle();
      say(sMsg, 'Deleted ' + j.deleted + ' saved work' + (j.deleted === 1 ? '' : 's') + '.', 'ok');
      return;
    }
    if (r.status === 403) { setBoss(false); say($('#lockMsg'), 'Session expired – enter the boss code again.', 'err'); return; }
    say(sMsg, 'Could not delete the saved work.', 'err');
  } catch (e) { say(sMsg, 'Could not reach the server.', 'err'); }
  btn.disabled = sketchTotal === 0;
}
$('#openSketch').addEventListener('click', openSketch);
$('#sclose').addEventListener('click', closeSketch);
$('#sclear').addEventListener('click', clearSketch);
sketchEl.addEventListener('click', e => { if (e.target === sketchEl) closeSketch(); });

/* ---------- go ---------- */
showPen(); showToggles(); fullRender(); showMyCode();
})();
</script>
</body>
</html>
