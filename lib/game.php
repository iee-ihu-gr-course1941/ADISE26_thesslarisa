<?php
/**
 * game.php - game status, reset, card dealing, timeout and scoreboard.
 */
require_once __DIR__ . '/dbconnect2.php';

const TURN_TIMEOUT_SECONDS = 180;   // 3 minutes of inactivity -> opponent may claim the win
const MAX_CONSEC_PASSES    = 4;     // 4 passes in a row = cyclic deadlock = draw

/** Exception carrying the HTTP status code the router must send. */
class ApiException extends Exception
{
    public int $httpCode;
    public function __construct(int $httpCode, string $message)
    {
        parent::__construct($message, $httpCode);
        $this->httpCode = $httpCode;
    }
}

function opponent(string $color): string
{
    return $color === 'R' ? 'B' : 'R';
}

/** Runs $fn inside a transaction; rolls back on any exception. */
function in_tx(callable $fn)
{
    $db = db_connect();
    $db->begin_transaction();
    try {
        $r = $fn();
        $db->commit();
        return $r;
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}

/** Parsed JSON request body (cached). Empty body -> []. */
function request_body(): array
{
    static $body = null;
    if ($body !== null) {
        return $body;
    }
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return $body = [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        throw new ApiException(400, 'Request body must be a valid JSON object');
    }
    return $body = $data;
}

/** Validates an integer field coming from JSON / URL. */
function int_param($value, string $name): int
{
    if ($value === null || is_bool($value) || is_array($value)
        || filter_var($value, FILTER_VALIDATE_INT) === false) {
        throw new ApiException(400, "Field '$name' must be an integer");
    }
    return (int)$value;
}

// ---------------------------------------------------------------- status ----

function get_status(bool $lock = false): array
{
    $sql = 'SELECT status, p_turn, result, win_reason, consec_passes, version, last_change, last_action,
                   TIMESTAMPDIFF(SECOND, last_action, NOW()) AS idle_seconds
            FROM game_status WHERE id = 1' . ($lock ? ' FOR UPDATE' : '');
    $row = db_one($sql);
    if (!$row) {
        db_exec("INSERT IGNORE INTO game_status (id, status, p_turn) VALUES (1, 'not active', 'R')");
        return get_status($lock);
    }
    $row['consec_passes'] = (int)$row['consec_passes'];
    $row['version']       = (int)$row['version'];
    $row['idle_seconds']  = max(0, (int)$row['idle_seconds']);
    return $row;
}

/** Marks that something changed (clients compare `version`). */
function touch_game(): void
{
    db_exec('UPDATE game_status SET version = version + 1, last_change = NOW(), last_action = NOW() WHERE id = 1');
}

/**
 * Lightweight payload for GET /api/status. $player is the authenticated
 * caller (or null) - it only influences `you` and `can_claim_timeout`.
 */
function status_payload(?array $player): array
{
    $s = get_status();
    $hasLegal = null;
    if ($s['status'] === 'started') {
        $hasLegal = has_any_legal_move($s['p_turn']);
    }
    $expired = $s['status'] === 'started' && $s['idle_seconds'] > TURN_TIMEOUT_SECONDS;
    $canClaim = $expired && $player !== null && $player['piece_color'] !== $s['p_turn'];

    $names = ['R' => null, 'B' => null];
    foreach (db_all('SELECT piece_color, username FROM players') as $p) {
        $names[$p['piece_color']] = $p['username'];
    }

    return [
        'status'            => $s['status'],
        'p_turn'            => $s['p_turn'],
        'result'            => $s['result'],
        'win_reason'        => $s['win_reason'],
        'last_change'       => $s['last_change'],
        'version'           => $s['version'],
        'has_legal_moves'   => $hasLegal,
        'can_claim_timeout' => $canClaim,
        'idle_seconds'      => $s['idle_seconds'],
        'timeout_seconds'   => TURN_TIMEOUT_SECONDS,
        'consec_passes'     => $s['consec_passes'],
        'players'           => $names,
        'you'               => $player['piece_color'] ?? null,
    ];
}

// ----------------------------------------------------------------- cards ----

/** Randomly deals 5 distinct cards: 2 Red, 2 Blue, 1 side. */
function deal_cards(): void
{
    $ids = array_column(db_all('SELECT card_id FROM cards_deck ORDER BY RAND() LIMIT 5'), 'card_id');
    if (count($ids) < 5) {
        throw new ApiException(500, 'cards_deck is not populated (run sql/schema.sql)');
    }
    db_exec('DELETE FROM game_cards');
    $layout = [['R_HAND', 1], ['R_HAND', 2], ['B_HAND', 1], ['B_HAND', 2], ['SIDE', 1]];
    foreach ($layout as $i => [$loc, $slot]) {
        $cid = (int)$ids[$i];
        db_exec('INSERT INTO game_cards (location, slot, card_id) VALUES (?, ?, ?)', 'sii', [$loc, $slot, $cid]);
    }
}

/** Used card goes to SIDE, previous SIDE card goes to the player's hand. */
function rotate_cards(string $color, int $cardId): void
{
    $side = db_one("SELECT card_id FROM game_cards WHERE location = 'SIDE'");
    if (!$side) {
        throw new ApiException(500, 'Side card missing');
    }
    $sideId = (int)$side['card_id'];
    db_exec('UPDATE game_cards SET card_id = ? WHERE location = ? AND card_id = ?', 'isi', [$sideId, $color . '_HAND', $cardId]);
    db_exec("UPDATE game_cards SET card_id = ? WHERE location = 'SIDE'", 'i', [$cardId]);
}

// ----------------------------------------------------------------- reset ----

function reset_game(): void
{
    in_tx(function () {
        get_status(true);                       // lock the status row
        db_exec('DELETE FROM players');
        db_exec('DELETE FROM board');
        db_exec('INSERT INTO board (x, y, piece_color, piece) SELECT x, y, piece_color, piece FROM board_empty');
        db_exec('DELETE FROM move_history');
        deal_cards();
        db_exec("UPDATE game_status
                 SET status = 'not active', p_turn = 'R', result = NULL, win_reason = NULL, consec_passes = 0,
                     version = version + 1, last_change = NOW(), last_action = NOW()
                 WHERE id = 1");
    });
}

// ---------------------------------------------------------- end of game ----

/**
 * Ends the game. $result: 'R' | 'B' | 'D'. Must be called inside a transaction.
 * $status is 'ended' (normal) or 'aborted' (timeout).
 */
function finish_game(string $result, string $reason, string $status = 'ended'): void
{
    db_exec('UPDATE game_status
             SET status = ?, result = ?, win_reason = ?, version = version + 1, last_change = NOW(), last_action = NOW()
             WHERE id = 1', 'sss', [$status, $result, $reason]);
    record_scoreboard($result);
}

/** Adds the finished game to the scoreboard of both registered players. */
function record_scoreboard(string $result): void
{
    foreach (db_all('SELECT username, piece_color FROM players') as $p) {
        $win  = ($result === $p['piece_color']) ? 1 : 0;
        $draw = ($result === 'D') ? 1 : 0;
        $loss = (!$win && !$draw) ? 1 : 0;
        db_exec(
            'INSERT INTO scoreboard (username, wins, losses, draws, games_played) VALUES (?, ?, ?, ?, 1)
             ON DUPLICATE KEY UPDATE wins = wins + VALUES(wins), losses = losses + VALUES(losses),
                                     draws = draws + VALUES(draws), games_played = games_played + 1,
                                     updated_at = NOW()',
            'siii', [$p['username'], $win, $loss, $draw]
        );
    }
}

function get_scoreboard(int $limit = 20): array
{
    $rows = db_all(
        'SELECT username, wins, losses, draws, games_played FROM scoreboard
         ORDER BY wins DESC, games_played ASC, username ASC LIMIT ?', 'i', [$limit]
    );
    foreach ($rows as &$r) {
        foreach (['wins', 'losses', 'draws', 'games_played'] as $k) {
            $r[$k] = (int)$r[$k];
        }
    }
    return $rows;
}

// --------------------------------------------------------------- timeout ----

/** The waiting player claims the win because the player on turn was idle > 3 min. */
function claim_timeout(array $player): array
{
    return in_tx(function () use ($player) {
        $s = get_status(true);
        if ($s['status'] !== 'started') {
            throw new ApiException(409, 'Game is not in progress');
        }
        if ($player['piece_color'] === $s['p_turn']) {
            throw new ApiException(403, 'You cannot claim a timeout on your own turn');
        }
        if ($s['idle_seconds'] <= TURN_TIMEOUT_SECONDS) {
            throw new ApiException(409, 'Turn timer has not expired yet (' . (TURN_TIMEOUT_SECONDS - $s['idle_seconds']) . ' s left)');
        }
        finish_game($player['piece_color'], 'timeout', 'aborted');
        return ['message' => 'Victory by timeout', 'result' => $player['piece_color'], 'status' => 'aborted'];
    });
}
