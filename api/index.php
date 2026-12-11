<?php
/**
 * api/index.php - REST front-controller for the Onitama API.
 * All requests (/api/...) are routed here by .htaccess.
 */
require_once __DIR__ . '/../lib/game.php';
require_once __DIR__ . '/../lib/board.php';
require_once __DIR__ . '/../lib/players.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function json_out(int $code, $data): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    exit;
}

function allow(string $method, array $allowed): void
{
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        throw new ApiException(405, 'Method not allowed');
    }
}

/** Path after the directory that holds index.php, e.g. "board/piece/3/1". */
function route_segments(): array
{
    $uri = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
    $base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
    if ($base !== '' && strpos($uri, $base) === 0) {
        $path = substr($uri, strlen($base));
    } elseif (($pos = strpos($uri, '/api/')) !== false) {
        $path = substr($uri, $pos + 4);
    } else {
        $path = $uri;
    }
    $path = trim($path, '/');
    if (strpos($path, 'index.php') === 0) {
        $path = trim(substr($path, 9), '/');
    }
    return $path === '' ? [] : explode('/', $path);
}

set_exception_handler(function (Throwable $e) {
    if ($e instanceof ApiException) {
        json_out($e->httpCode, ['error' => $e->getMessage()]);
    }
    error_log('[onitama] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    json_out(500, ['error' => 'Internal server error']);
});

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'POST' && !empty($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'])) {
    $method = strtoupper($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']);
}
if ($method === 'OPTIONS') {
    header('Allow: GET, POST, PUT, OPTIONS');
    http_response_code(204);
    exit;
}
$seg = route_segments();
$res = $seg[0] ?? '';

switch ($res) {
    // ---------------------------------------------------------------- board
    case 'board':
        if (count($seg) === 1) {
            allow($method, ['GET', 'POST']);
            if ($method === 'GET') {
                json_out(200, board_payload(optional_player()));
            }
            do_reset();
        }
        if (count($seg) === 4 && $seg[1] === 'piece') {
            allow($method, ['GET', 'PUT']);
            $x = int_param($seg[2], 'x');
            $y = int_param($seg[3], 'y');
            if ($method === 'GET') {
                $cid = isset($_GET['card_id']) && $_GET['card_id'] !== '' ? int_param($_GET['card_id'], 'card_id') : null;
                json_out(200, piece_info($x, $y, $cid));
            }
            $player = require_player();
            $b = request_body();
            json_out(200, execute_move(
                $player['piece_color'], $x, $y,
                int_param($b['to_x'] ?? null, 'to_x'),
                int_param($b['to_y'] ?? null, 'to_y'),
                int_param($b['card_id'] ?? null, 'card_id')
            ));
        }
        throw new ApiException(404, 'Unknown board resource');

    case 'reset':
        allow($method, ['POST']);
        do_reset();

    // ----------------------------------------------------------------- pass
    case 'pass':
        allow($method, ['POST']);
        $player = require_player();
        json_out(200, execute_pass($player['piece_color'], int_param(request_body()['card_id'] ?? null, 'card_id')));

    // -------------------------------------------------------------- players
    case 'players':
        if (count($seg) === 1) {
            allow($method, ['GET']);
            json_out(200, list_players());
        }
        if (count($seg) === 2) {
            allow($method, ['PUT']);
            $b = request_body();
            if (!isset($b['username']) || !is_string($b['username'])) {
                throw new ApiException(400, "Field 'username' (string) is required");
            }
            json_out(201, register_player($seg[1], $b['username']));
        }
        throw new ApiException(404, 'Unknown players resource');

    // --------------------------------------------------------------- status
    case 'status':
        allow($method, ['GET']);
        json_out(200, status_payload(optional_player()));

    case 'timeout':
        allow($method, ['POST']);
        json_out(200, claim_timeout(require_player()));

    case 'scoreboard':
        allow($method, ['GET']);
        json_out(200, get_scoreboard(20));

    default:
        throw new ApiException(404, 'Unknown endpoint');
}

/** POST /api/board and POST /api/reset. A running game can only be reset by one of its players. */
function do_reset(): void
{
    $s = get_status();
    if ($s['status'] === 'started' && optional_player() === null) {
        throw new ApiException(403, 'A game is in progress - only a participating player may reset it');
    }
    reset_game();
    json_out(200, ['message' => 'Game reset', 'status' => status_payload(null)]);
}
