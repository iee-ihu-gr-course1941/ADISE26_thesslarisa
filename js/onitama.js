/* Onitama front-end: jQuery + AJAX polling. All rules are enforced by the PHP API;
   the client only highlights moves that the server itself reported as valid. */
$(function () {
  'use strict';

  const API = 'api';                    // relative -> works in sub-directories and on users.iee.ihu.gr/~user/...
  const POLL_MS = 2000;
  const REASONS = { stone: 'Way of the Stone', stream: 'Way of the Stream', timeout: 'timeout', deadlock: 'deadlock' };
  const COLOR_NAME = { R: 'Red', B: 'Blue' };

  const S = {
    token: sessionStorage.getItem('onitama_token'),   // sessionStorage: two tabs = two players
    color: sessionStorage.getItem('onitama_color'),
    version: null, status: null, data: null,
    selPiece: null, selCard: null, moveMap: null,      // moveMap: card_id -> destinations for selPiece
    busy: false
  };

  // ------------------------------------------------------------------ AJAX
  function call(method, path, body) {
    const headers = S.token ? { 'X-Token': S.token } : {};
    let httpMethod = method;
    if (method === 'PUT' || method === 'DELETE') {
      httpMethod = 'POST';
      headers['X-HTTP-Method-Override'] = method;
    }
    return $.ajax({
      url: API + '/' + path, method: httpMethod, dataType: 'json', cache: false,
      contentType: 'application/json',
      data: body ? JSON.stringify(body) : undefined,
      headers: headers
    });
  }
  function errText(xhr) {
    return (xhr.responseJSON && xhr.responseJSON.error) || ('Network error (' + xhr.status + ')');
  }
  function say(text, kind) { $('#msg').attr('class', kind || '').text(text || ''); }

  function saveSession(token, color) {
    S.token = token; S.color = color;
    sessionStorage.setItem('onitama_token', token);
    sessionStorage.setItem('onitama_color', color);
  }
  function clearSession() {
    S.token = null; S.color = null;
    sessionStorage.removeItem('onitama_token');
    sessionStorage.removeItem('onitama_color');
  }

  // --------------------------------------------------------------- helpers
  const flipped = () => S.color === 'B';          // Blue sees the board rotated so own pieces are at the bottom
  const started = () => S.status && S.status.status === 'started';
  const myTurn = () => started() && S.color && S.status.p_turn === S.color;
  const cellAt = (x, y) => S.data && S.data.board.find(c => c.x === x && c.y === y);
  function allCards() {
    const c = S.data ? S.data.cards : null;
    return c ? [].concat(c.R_HAND, c.B_HAND, c.SIDE ? [c.SIDE] : []) : [];
  }

  // ------------------------------------------------------------- rendering
  function renderBoard() {
    const $b = $('#board').empty();
    const ys = flipped() ? [1, 2, 3, 4, 5] : [5, 4, 3, 2, 1];
    const xs = flipped() ? [5, 4, 3, 2, 1] : [1, 2, 3, 4, 5];
    ys.forEach(y => xs.forEach(x => {
      const c = cellAt(x, y);
      const $c = $('<div class="cell" role="gridcell">').attr({ 'data-x': x, 'data-y': y, 'data-coord': x + ',' + y });
      if (x === 3 && y === 1) $c.addClass('temple-R').attr('title', "Red's Temple Arch");
      if (x === 3 && y === 5) $c.addClass('temple-B').attr('title', "Blue's Temple Arch");
      if (c && c.piece) {
        const $p = $('<div class="piece">').addClass('p-' + c.piece_color + ' t-' + c.piece)
          .text(c.piece === 'M' ? '師' : '弟')
          .attr('title', COLOR_NAME[c.piece_color] + (c.piece === 'M' ? ' Master' : ' Student'));
        if (c.piece_color === S.color) $p.addClass('mine');
        $c.append($p);
      }
      $b.append($c);
    }));
    applyHighlights();
  }

  function applyHighlights() {
    $('#board .cell').removeClass('selected target capture');
    if (S.selPiece) {
      $('#board .cell[data-x=' + S.selPiece.x + '][data-y=' + S.selPiece.y + ']').addClass('selected');
      if (S.selCard && S.moveMap && S.moveMap[S.selCard]) {
        S.moveMap[S.selCard].forEach(d => {
          $('#board .cell[data-x=' + d.x + '][data-y=' + d.y + ']').addClass('target').toggleClass('capture', d.capture);
        });
      }
    }
    $('.card.mine').each(function () {
      const id = +$(this).data('id');
      $(this).toggleClass('selected', id === S.selCard)
             .toggleClass('dim', !!(S.moveMap && !(S.moveMap[id] && S.moveMap[id].length)));
    });
  }

  /** Mini 5x5 movement diagram built from the card's JSON vectors. */
  function diagram(moves, owner) {
    const hit = {};
    moves.forEach(m => {
      let dx = m[0], dy = m[1];
      if (owner === 'B') { dx = -dx; dy = -dy; }          // Blue moves the other way
      if (flipped())     { dx = -dx; dy = -dy; }          // board is shown rotated to Blue
      hit[(2 + dx) + ',' + (2 - dy)] = true;               // screen row grows downwards
    });
    const $d = $('<div class="diagram" aria-hidden="true">');
    for (let r = 0; r < 5; r++) for (let c = 0; c < 5; c++) {
      $('<i>').toggleClass('d-center', r === 2 && c === 2).toggleClass('d-move', !!hit[c + ',' + r]).appendTo($d);
    }
    return $d;
  }

  function cardEl(card, owner, mine) {
    const $c = $('<div class="card">').attr('data-id', card.card_id).addClass('owner-' + owner);
    $c.append($('<div class="card-name">').text(card.name)).append(diagram(card.moves, owner));
    if (mine) $c.addClass('mine').attr({ tabindex: 0, role: 'button', 'aria-label': 'Select card ' + card.name });
    return $c;
  }

  function renderCards() {
    const cards = S.data.cards, me = S.color || 'R', opp = me === 'R' ? 'B' : 'R';
    const names = S.status.players;
    $('#title-bottom').text((S.color ? 'You' : COLOR_NAME[me]) + ' – ' + (names[me] || COLOR_NAME[me]));
    $('#title-top').text((S.color ? 'Opponent' : COLOR_NAME[opp]) + ' – ' + (names[opp] || COLOR_NAME[opp]));
    $('#cards-bottom').empty().append(cards[me + '_HAND'].map(c => cardEl(c, me, S.color === me)));
    $('#cards-top').empty().append(cards[opp + '_HAND'].map(c => cardEl(c, opp, false)));
    const $side = $('#cards-side').empty();
    const next = started() ? S.status.p_turn : 'R';
    if (cards.SIDE) $side.append(cardEl(cards.SIDE, next, false));
    $('#side-note').text(cards.SIDE ? '(goes to the player who moves next)' : '');
    applyHighlights();
  }

  function renderLog() {
    const $l = $('#log').empty();
    S.data.history.forEach(h => {
      const who = COLOR_NAME[h.player_color];
      const txt = h.action === 'pass'
        ? who + ' passed, discarding ' + h.card_name
        : who + ' ' + (h.piece === 'M' ? 'Master' : 'Student') + ' (' + h.from_x + ',' + h.from_y + ') → (' + h.to_x + ',' + h.to_y + ') with ' + h.card_name +
          (h.captured ? ' – captured ' + (h.captured === 'M' ? 'the Master' : 'a Student') : '');
      $('<li>').addClass(h.player_color).text(txt).appendTo($l);
    });
    const el = $l.get(0); el.scrollTop = el.scrollHeight;
  }

  function resultText(st) {
    if (st.result === 'D') return 'Draw by deadlock';
    const by = st.win_reason === 'timeout' ? ' (opponent timed out)' : ' by the ' + (REASONS[st.win_reason] || 'rules');
    const name = st.players[st.result] ? ' – ' + st.players[st.result] : '';
    return COLOR_NAME[st.result] + ' wins' + name + by;
  }

  function renderStatus() {
    const st = S.status;
    $('#name-R').text(st.players.R ? 'Red – ' + st.players.R : 'Red – free seat');
    $('#name-B').text(st.players.B ? 'Blue – ' + st.players.B : 'Blue – free seat');
    $('.who-R').toggleClass('on-turn', started() && st.p_turn === 'R');
    $('.who-B').toggleClass('on-turn', started() && st.p_turn === 'B');

    let text;
    switch (st.status) {
      case 'not active':  text = 'Waiting for players – pick a side to join.'; break;
      case 'initialized': text = 'Waiting for the opponent to join…'; break;
      case 'started':
        text = myTurn() ? 'Your turn' : (S.color ? "Opponent's turn" : COLOR_NAME[st.p_turn] + "'s turn");
        if (myTurn() && st.has_legal_moves === false) text += ' – no legal move: pass with a card';
        if (st.idle_seconds > 30) text += ' · idle ' + st.idle_seconds + ' s / ' + st.timeout_seconds + ' s';
        break;
      default: text = resultText(st);
    }
    $('#status-text').text(text);

    const joined = !!S.color;
    $('#join').prop('hidden', joined || !(st.status === 'not active' || st.status === 'initialized'));
    $('#btn-pass').prop('hidden', !(myTurn() && st.has_legal_moves === false));
    $('#btn-timeout').prop('hidden', !st.can_claim_timeout);
  }

  function renderAll() {
    renderStatus(); renderBoard(); renderCards(); renderLog();
  }

  // --------------------------------------------------------------- polling
  function poll() {
    const d = $.Deferred();
    call('GET', 'status').done(function (st) {
      S.status = st;
      if (S.token && !st.you) { clearSession(); }                    // game was reset: old token is dead
      if (S.data === null || S.version !== st.version) {
        call('GET', 'board').done(function (b) {
          S.version = b.status.version; S.status = b.status; S.data = b;
          clearSelection(true);
          renderAll();
        }).fail(x => say(errText(x), 'error')).always(() => d.resolve());
      } else {
        renderStatus();                                              // only text/timers: no board redraw, no flicker
        d.resolve();
      }
    }).fail(function (x) { $('#status-text').text('Connection lost – retrying…'); d.resolve(); });
    return d.promise();
  }
  (function loop() { poll().always(() => setTimeout(loop, POLL_MS)); })();

  // ------------------------------------------------------------- selection
  function clearSelection(keepMsg) {
    S.selPiece = null; S.selCard = null; S.moveMap = null;
    if (!keepMsg) say('');
    if (S.data) applyHighlights();
  }

  function selectPiece(x, y) {
    if (S.selPiece && S.selPiece.x === x && S.selPiece.y === y) { return clearSelection(); }
    S.selPiece = { x: x, y: y }; S.moveMap = null;
    applyHighlights();
    call('GET', 'board/piece/' + x + '/' + y).done(function (r) {
      if (!S.selPiece || S.selPiece.x !== x || S.selPiece.y !== y) return;
      S.moveMap = {};
      r.moves_by_card.forEach(m => { S.moveMap[m.card_id] = m.destinations; });
      applyHighlights();
      say(S.selCard ? '' : 'Now choose one of your cards.');
    }).fail(x2 => say(errText(x2), 'error'));
  }

  $('#board').on('click', '.cell', function () {
    if (!myTurn() || S.busy) return;
    const x = +$(this).data('x'), y = +$(this).data('y');
    if (S.selPiece && S.selCard && $(this).hasClass('target')) {
      return doMove(S.selPiece.x, S.selPiece.y, x, y, S.selCard);
    }
    const c = cellAt(x, y);
    if (c && c.piece_color === S.color) selectPiece(x, y); else clearSelection();
  });

  function pickCard() {
    if (!myTurn()) return;
    const id = +$(this).data('id');
    S.selCard = (S.selCard === id) ? null : id;
    applyHighlights();
    if (S.selCard && !S.selPiece) say('Now choose one of your pieces.');
  }
  $('#cards-bottom').on('click', '.card.mine', pickCard)
    .on('keydown', '.card.mine', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pickCard.call(this); } });

  // --------------------------------------------------------------- actions
  function afterAction(msg) { clearSelection(true); say(msg, 'ok'); poll(); }

  function doMove(fx, fy, tx, ty, cardId) {
    if (!S.token) return say('Join the game first.', 'error');
    S.busy = true;
    call('PUT', 'board/piece/' + fx + '/' + fy, { to_x: tx, to_y: ty, card_id: cardId })
      .done(r => afterAction(r.message))
      .fail(x => say(errText(x), 'error'))
      .always(() => { S.busy = false; });
  }

  function doPass(cardId) {
    if (!S.token) return say('Join the game first.', 'error');
    call('POST', 'pass', { card_id: cardId })
      .done(r => afterAction(r.message))
      .fail(x => say(errText(x), 'error'));
  }

  $('#btn-pass').on('click', function () {
    if (!S.selCard) return say('Select the card you want to discard, then press Pass.', 'error');
    doPass(S.selCard);
  });

  $('#btn-timeout').on('click', function () {
    call('POST', 'timeout').done(r => afterAction(r.message)).fail(x => say(errText(x), 'error'));
  });

  function join(color) {
    const name = $.trim($('#username').val());
    if (!name) return say('Enter a name first.', 'error');
    call('PUT', 'players/' + color, { username: name }).done(function (r) {
      saveSession(r.token, r.piece_color);
      S.version = null;                                  // force a board reload
      say('Welcome, ' + r.username + '! You play ' + COLOR_NAME[r.piece_color] + '.', 'ok');
      poll();
    }).fail(x => say(errText(x), 'error'));
  }
  $('#join-R').on('click', () => join('R'));
  $('#join-B').on('click', () => join('B'));

  $('#btn-reset').on('click', function () {
    if (!window.confirm('Reset the game? Both players are removed and the cards are dealt again.')) return;
    call('POST', 'reset').done(function () {
      clearSession(); S.version = null; clearSelection(true); say('Game reset.', 'ok'); poll();
    }).fail(x => say(errText(x), 'error'));
  });

  // ------------------------------------------------------ text command bar
  function cardIdByName(name) {
    const c = allCards().find(k => k.name.toLowerCase() === name.toLowerCase());
    return c ? c.card_id : null;
  }
  function runCommand(text) {
    const t = $.trim(text);
    let m;
    if ((m = t.match(/^MOVE\s+(\d)\s*,\s*(\d)\s+TO\s+(\d)\s*,\s*(\d)\s+USING\s+([A-Za-z]+)$/i))) {
      const id = cardIdByName(m[5]);
      if (!id) return say('Unknown card "' + m[5] + '".', 'error');
      return doMove(+m[1], +m[2], +m[3], +m[4], id);
    }
    if ((m = t.match(/^PASS\s+USING\s+([A-Za-z]+)$/i))) {
      const id = cardIdByName(m[1]);
      if (!id) return say('Unknown card "' + m[1] + '".', 'error');
      return doPass(id);
    }
    say('Unrecognised command. Use: MOVE x,y TO x,y USING CARD  or  PASS USING CARD', 'error');
  }
  $('#cmd-form').on('submit', function (e) {
    e.preventDefault();
    const v = $('#cmd').val();
    if (!$.trim(v)) return;
    runCommand(v);
    $('#cmd').val('');
  });

  // ------------------------------------------------------------ scoreboard
  function openScoreboard() {
    call('GET', 'scoreboard').done(function (rows) {
      const $tb = $('#score-table tbody').empty();
      if (!rows.length) $tb.append($('<tr>').append($('<td colspan="6">').text('No finished games yet.')));
      rows.forEach((r, i) => {
        const $tr = $('<tr>');
        [i + 1, r.username, r.wins, r.losses, r.draws, r.games_played].forEach(v => $tr.append($('<td>').text(v)));
        $tb.append($tr);
      });
      $('#modal').prop('hidden', false);
      $('#modal-close').trigger('focus');
    }).fail(x => say(errText(x), 'error'));
  }
  $('#btn-score').on('click', openScoreboard);
  $('#modal-close').on('click', () => $('#modal').prop('hidden', true));
  $('#modal').on('click', function (e) { if (e.target === this) $(this).prop('hidden', true); });
  $(document).on('keydown', e => { if (e.key === 'Escape') $('#modal').prop('hidden', true); });
});
