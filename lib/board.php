<?php
/**
 * board.php - board retrieval, move validation/execution, capture, win checks,
 *             legal-move detection and the pass (deadlock) rule.
 * Everything is enforced here on the server; the client is never trusted.
 */
require_once __DIR__ . '/game.php';

/** Temple Arch (x, y) belonging to a colour. Red = (3,1), Blue = (3,5). */
function temple_of(string $color): array
{
    return $color === 'R' ? [3, 1] : [3, 5];
}

function get_board_cells(): array
{
    $rows = db_all('SELECT x, y, piece_color, piece FROM board ORDER BY y DESC, x ASC');
    foreach ($rows as &$r) {
        $r['x'] = (int)$r['x'];
        $r['y'] = (int)$r['y'];
    }
    unset($r);
    return $rows;
}

/** Board as map "x,y" => cell. */
function board_map(): array
{
    $m = [];
    foreach (get_board_cells() as $c) {
        $m[$c['x'] . ',' . $c['y']] = $c;
    }
    return $m;
}

/** ['R_HAND' => [card, card], 'B_HAND' => [...], 'SIDE' => card|null] */
function get_cards_state(): array
{
    $rows = db_all(
        'SELECT g.location, c.card_id, c.name, c.moves
         FROM game_cards g JOIN cards_deck c ON c.card_id = g.card_id
         ORDER BY g.location, g.slot'
    );
    $out = ['R_HAND' => [], 'B_HAND' => [], 'SIDE' => null];
    foreach ($rows as $r) {
        $card = [
            'card_id' => (int)$r['card_id'],
            'name'    => $r['name'],
            'moves'   => json_decode($r['moves'], true),
        ];
        if ($r['location'] === 'SIDE') {
            $out['SIDE'] = $card;
        } else {
            $out[$r['location']][] = $card;
        }
    }
    return $out;
}

function find_card_in_hand(string $color, int $cardId): ?array
{
    foreach (get_cards_state()[$color . '_HAND'] as $c) {
        if ($c['card_id'] === $cardId) {
            return $c;
        }
    }
    return null;
}

/** Vectors are defined for Red; Blue's are negated on both axes. */
function oriented_moves(array $moves, string $color): array
{
    $out = [];
    foreach ($moves as [$dx, $dy]) {
        $out[] = $color === 'B' ? [-$dx, -$dy] : [$dx, $dy];
    }
    return $out;
}

/** Reachable squares for the piece at (x,y) of $color with a card's raw vectors. */
function destinations(array $map, int $x, int $y, string $color, array $rawMoves): array
{
    $dest = [];
    foreach (oriented_moves($rawMoves, $color) as [$dx, $dy]) {
        $tx = $x + $dx;
        $ty = $y + $dy;
        if ($tx < 1 || $tx > 5 || $ty < 1 || $ty > 5) {
            continue;
        }
        $t = $map["$tx,$ty"] ?? null;
        if ($t === null || $t['piece_color'] === $color) {
            continue;               // friendly piece blocks the square
        }
        $dest[] = ['x' => $tx, 'y' => $ty, 'capture' => $t['piece_color'] !== null];
    }
    return $dest;
}

/** True if at least one piece can make at least one move with one of the two cards. */
function has_any_legal_move(string $playerColor): bool
{
    $map  = board_map();
    $hand = get_cards_state()[$playerColor . '_HAND'];
    foreach ($map as $cell) {
        if ($cell['piece_color'] !== $playerColor) {
            continue;
        }
        foreach ($hand as $card) {
            if (destinations($map, $cell['x'], $cell['y'], $playerColor, $card['moves'])) {
                return true;
            }
        }
    }
    return false;
}

/** GET /api/board/piece/{x}/{y} */
function piece_info(int $x, int $y, ?int $cardId): array
{
    if ($x < 1 || $x > 5 || $y < 1 || $y > 5) {
        throw new ApiException(400, 'Coordinates must be between 1 and 5');
    }
    $map  = board_map();
    $cell = $map["$x,$y"] ?? null;
    if ($cell === null || $cell['piece'] === null) {
        throw new ApiException(404, "No piece at ($x,$y)");
    }
    $color = $cell['piece_color'];
    $hand  = get_cards_state()[$color . '_HAND'];
    $info  = ['x' => $x, 'y' => $y, 'piece_color' => $color, 'piece' => $cell['piece']];

    if ($cardId !== null) {
        $card = null;
        foreach ($hand as $c) {
            if ($c['card_id'] === $cardId) { $card = $c; }
        }
        if (!$card) {
            throw new ApiException(400, "Card $cardId is not in the {$color} hand");
        }
        $info['card_id']      = $cardId;
        $info['destinations'] = destinations($map, $x, $y, $color, $card['moves']);
        return $info;
    }
    $info['moves_by_card'] = [];
    foreach ($hand as $c) {
        $info['moves_by_card'][] = [
            'card_id'      => $c['card_id'],
            'name'         => $c['name'],
            'destinations' => destinations($map, $x, $y, $color, $c['moves']),
        ];
    }
    return $info;
}

function record_history(string $color, string $action, ?int $fx, ?int $fy, ?int $tx, ?int $ty,
                        int $cardId, ?string $piece, ?string $captured): void
{
    db_exec(
        'INSERT INTO move_history (move_no, player_color, action, from_x, from_y, to_x, to_y, card_id, piece, captured)
         SELECT COALESCE(MAX(move_no), 0) + 1, ?, ?, ?, ?, ?, ?, ?, ?, ? FROM move_history',
        'ssiiiiiss', [$color, $action, $fx, $fy, $tx, $ty, $cardId, $piece, $captured]
    );
}

function get_history(int $limit = 40): array
{
    $rows = db_all(
        'SELECT h.move_no, h.player_color, h.action, h.from_x, h.from_y, h.to_x, h.to_y,
                h.piece, h.captured, c.name AS card_name
         FROM move_history h JOIN cards_deck c ON c.card_id = h.card_id
         ORDER BY h.move_no DESC LIMIT ?', 'i', [$limit]
    );
    foreach ($rows as &$r) {
        foreach (['move_no', 'from_x', 'from_y', 'to_x', 'to_y'] as $k) {
            if ($r[$k] !== null) { $r[$k] = (int)$r[$k]; }
        }
    }
    unset($r);
    return array_reverse($rows);
}

function advance_turn(string $next, int $passes): void
{
    db_exec('UPDATE game_status SET p_turn = ?, consec_passes = ?, version = version + 1,
             last_change = NOW(), last_action = NOW() WHERE id = 1', 'si', [$next, $passes]);
}

/** PUT /api/board/piece/{x}/{y} */
function execute_move(string $color, int $fx, int $fy, int $tx, int $ty, int $cardId): array
{
    return in_tx(function () use ($color, $fx, $fy, $tx, $ty, $cardId) {
        $s = get_status(true);
        if ($s['status'] !== 'started') {
            throw new ApiException(409, 'Game is not in progress');
        }
        if ($s['p_turn'] !== $color) {
            throw new ApiException(403, 'It is not your turn');
        }
        foreach ([$fx, $fy, $tx, $ty] as $c) {
            if ($c < 1 || $c > 5) {
                throw new ApiException(400, 'Coordinates must be between 1 and 5');
            }
        }
        $map  = board_map();
        $from = $map["$fx,$fy"];
        if ($from['piece'] === null) {
            throw new ApiException(404, "No piece at ($fx,$fy)");
        }
        if ($from['piece_color'] !== $color) {
            throw new ApiException(403, 'That piece is not yours');
        }
        $card = find_card_in_hand($color, $cardId);
        if (!$card) {
            throw new ApiException(400, 'That card is not in your hand');
        }
        $legal = false;
        foreach (destinations($map, $fx, $fy, $color, $card['moves']) as $d) {
            if ($d['x'] === $tx && $d['y'] === $ty) { $legal = true; break; }
        }
        if (!$legal) {
            throw new ApiException(400, "Illegal move: {$card['name']} cannot take this piece to ($tx,$ty)");
        }

        $captured = $map["$tx,$ty"]['piece'];          // null, 'S' or 'M' (friendly squares were excluded)
        $piece    = $from['piece'];

        db_exec('UPDATE board SET piece_color = ?, piece = ? WHERE x = ? AND y = ?', 'ssii', [$color, $piece, $tx, $ty]);
        db_exec('UPDATE board SET piece_color = NULL, piece = NULL WHERE x = ? AND y = ?', 'ii', [$fx, $fy]);
        rotate_cards($color, $cardId);
        record_history($color, 'move', $fx, $fy, $tx, $ty, $cardId, $piece, $captured);

        $reason = null;
        if ($captured === 'M') {
            $reason = 'stone';                                    // Way of the Stone
        } else {
            [$ax, $ay] = temple_of(opponent($color));
            if ($piece === 'M' && $tx === $ax && $ty === $ay) {
                $reason = 'stream';                               // Way of the Stream
            }
        }

        if ($reason !== null) {
            finish_game($color, $reason);
            return ['message' => 'Move accepted - game over', 'captured' => $captured,
                    'game_over' => true, 'result' => $color, 'win_reason' => $reason];
        }
        advance_turn(opponent($color), 0);
        return ['message' => 'Move accepted', 'captured' => $captured, 'game_over' => false, 'result' => null];
    });
}

/** POST /api/pass - only when the player has no legal move at all. */
function execute_pass(string $color, int $cardId): array
{
    return in_tx(function () use ($color, $cardId) {
        $s = get_status(true);
        if ($s['status'] !== 'started') {
            throw new ApiException(409, 'Game is not in progress');
        }
        if ($s['p_turn'] !== $color) {
            throw new ApiException(403, 'It is not your turn');
        }
        if (has_any_legal_move($color)) {
            throw new ApiException(409, 'You have a legal move - passing is not allowed');
        }
        if (!find_card_in_hand($color, $cardId)) {
            throw new ApiException(400, 'That card is not in your hand');
        }
        rotate_cards($color, $cardId);
        record_history($color, 'pass', null, null, null, null, $cardId, null, null);

        $passes = $s['consec_passes'] + 1;
        if ($passes >= MAX_CONSEC_PASSES) {
            finish_game('D', 'deadlock');
            return ['message' => 'Pass accepted - draw by deadlock', 'game_over' => true, 'result' => 'D'];
        }
        advance_turn(opponent($color), $passes);
        return ['message' => 'Pass accepted', 'game_over' => false, 'result' => null];
    });
}

/** GET /api/board */
function board_payload(?array $player): array
{
    return [
        'status'  => status_payload($player),
        'board'   => get_board_cells(),
        'cards'   => get_cards_state(),
        'history' => get_history(40),
    ];
}
