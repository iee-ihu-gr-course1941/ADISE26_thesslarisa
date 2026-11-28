<?php
/**
 * players.php - registration, token authentication.
 */
require_once __DIR__ . '/game.php';

/** Token from the X-Token header, falling back to the JSON body field "token". */
function request_token(): ?string
{
    $t = $_SERVER['HTTP_X_TOKEN'] ?? null;
    if (!$t && function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strcasecmp($k, 'X-Token') === 0) { $t = $v; break; }
        }
    }
    if (!$t) {
        $b = request_body();
        if (isset($b['token'])) { $t = $b['token']; }
    }
    return (is_string($t) && trim($t) !== '') ? trim($t) : null;
}

/** Authenticated player row {piece_color, username} or null. */
function optional_player(): ?array
{
    $t = request_token();
    if ($t === null || !preg_match('/^[0-9a-f]{32}$/', $t)) {
        return null;
    }
    return db_one('SELECT piece_color, username FROM players WHERE token = ?', 's', [$t]);
}

function require_player(): array
{
    if (request_token() === null) {
        throw new ApiException(401, 'Missing token (send it in the X-Token header)');
    }
    $p = optional_player();
    if (!$p) {
        throw new ApiException(401, 'Invalid token');
    }
    return $p;
}

/** Public list of players - tokens are never exposed. */
function list_players(): array
{
    return db_all('SELECT piece_color, username, joined_at FROM players ORDER BY piece_color DESC');
}

/** Seat registration: not active -> initialized -> started. */
function register_player(string $color, string $username): array
{
    $color = strtoupper($color);
    if ($color !== 'R' && $color !== 'B') {
        throw new ApiException(400, "Colour must be 'R' or 'B'");
    }
    $username = trim($username);
    if (!preg_match('/^[\p{L}\p{N}_\-. ]{1,30}$/u', $username)) {
        throw new ApiException(400, 'Username must be 1-30 letters, digits, space, dot, dash or underscore');
    }

    return in_tx(function () use ($color, $username) {
        $s = get_status(true);
        if ($s['status'] === 'ended' || $s['status'] === 'aborted') {
            throw new ApiException(409, 'Game is over - reset it before joining');
        }
        if ($s['status'] === 'started') {
            throw new ApiException(409, 'Game already started - both seats are taken');
        }
        $existing = db_all('SELECT piece_color, username FROM players');
        foreach ($existing as $p) {
            if ($p['piece_color'] === $color) {
                throw new ApiException(409, 'That colour is already taken');
            }
            if (strtolower($p['username']) === strtolower($username)) {
                throw new ApiException(409, 'That username is already used by the other player');
            }
        }
        $cards = db_one('SELECT COUNT(*) AS n FROM game_cards');
        if ((int)$cards['n'] < 5) {
            deal_cards();       // first use after installing the schema
        }
        $token = bin2hex(random_bytes(16));
        db_exec('INSERT INTO players (piece_color, username, token) VALUES (?, ?, ?)', 'sss', [$color, $username, $token]);

        $newStatus = (count($existing) + 1 >= 2) ? 'started' : 'initialized';
        db_exec('UPDATE game_status SET status = ?, version = version + 1, last_change = NOW(), last_action = NOW() WHERE id = 1', 's', [$newStatus]);

        return ['username' => $username, 'piece_color' => $color, 'token' => $token];
    });
}
