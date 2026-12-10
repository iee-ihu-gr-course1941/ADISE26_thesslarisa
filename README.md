# Onitama – Web Game / Διαδικτυακό Παιχνίδι

**ADISE – Dept. of Information and Electronic Engineering, IHU**

## Ομάδα Ανάπτυξης / Team Members
* **Athanasios Tourlakopoulos** (ΑΜ: `2022237`) - GitHub: `thanostaf`
* **Panagiotis Farmakis** (ΑΜ: `2021232`) — GitHub: `Farmakys`

🔗 **Live Demo (users.iee.ihu.gr):** `https://users.iee.ihu.gr/~iee2022237/onitama/`
---

# 🇬🇧 English

## 1. Project description
Two-player web implementation of the abstract strategy game **Onitama** (5×5 board, 16 move cards).
All rules are enforced on the server (pure PHP 8, no frameworks) behind a JSON REST API; the whole game state lives in MySQL/MariaDB, so games survive page refreshes. The front-end (HTML5, CSS3, jQuery 3 + AJAX) polls the API every 2 s and only redraws when the game `version` changes (no flicker).

Features: click-to-move UI with server-validated highlighting · text command bar (`MOVE 3,1 TO 3,2 USING TIGER`, `PASS USING TIGER`) · mini movement diagram generated from each card's JSON vectors · move log · **persistent scoreboard** · **3-minute turn timeout** claim · deadlock/pass rule with draw after 4 consecutive passes.

Rules summary: Red (`R`) starts at `y=1`, Blue (`B`) at `y=5`; Master `M` + 4 Students `S` each; Temple Arches Red `(3,1)`, Blue `(3,5)`. Blue's card vectors are negated. Win by capturing the enemy Master (*Stone*) or moving your Master onto the enemy Temple Arch (*Stream*). A move sends the used card to the side and the old side card to the player's hand.

## 2. Installation
1. **Local (XAMPP/WAMP):** copy the folder to `htdocs/onitama`, enable `mod_rewrite` and `AllowOverride All`.
2. Create a database (e.g. `onitama`, `utf8mb4_bin`) and import `sql/schema.sql`.
3. Edit `lib/db_upass.php` (`$DB_USER`, `$DB_PASS`, `$DB_NAME`). This file is in `.gitignore`.
4. Open `http://localhost/onitama/`. Press **Reset game** once to deal the cards, then open a second tab (or browser) – each tab is one player.
5. **users.iee.ihu.gr:** upload to `public_html/onitama`, import the schema in your own DB, edit `db_upass.php`. `lib/dbconnect2.php` detects the server and uses the Unix socket `/home/student/{user}/mysql/run/mysql.sock` (or `/home/staff/...`). If the account path cannot be detected, set `$DB_UNI_ACCOUNT` (e.g. `it/it21234`). Use `$DB_FORCE = 'local'|'uni'` to force a mode.

## 3. Database schema overview
| Table | Purpose |
|---|---|
| `board_empty` / `board` | Initial position template / live 5×5 board (`x`,`y`,`piece_color`,`piece`) |
| `players` | One row per seat: `piece_color` (PK), `username`, secret `token` |
| `game_status` | Single row: `status` (`not active`,`initialized`,`started`,`ended`,`aborted`), `p_turn`, `result` (`R`/`B`/`D`), `win_reason`, `consec_passes`, `version`, `last_change`, `last_action` |
| `cards_deck` | The 16 cards with their `[dx,dy]` vectors (JSON, Red's perspective) |
| `game_cards` | The 5 cards in play (`R_HAND`×2, `B_HAND`×2, `SIDE`×1) |
| `scoreboard` | `username`, `wins`, `losses`, `draws`, `games_played` |
| `move_history` | Every move / pass with card and captured piece |

## 4. REST API reference
Base URL: `…/onitama/api`. All bodies are `application/json`. Authenticated calls send the header `X-Token: <token>` (fallback: JSON field `token`). Errors return `{"error":"message"}`.

| Endpoint | Method | Headers | Request body | Response (JSON) | Error codes |
|---|---|---|---|---|---|
| `/board` | GET | optional `X-Token` | – | `{status:{…}, board:[{x,y,piece_color,piece}×25], cards:{R_HAND:[card,card], B_HAND:[…], SIDE:card}, history:[…]}` where `card={card_id,name,moves:[[dx,dy]…]}` | 500 |
| `/board` or `/reset` | POST | `X-Token` (required only while a game is `started`) | – | `{message:"Game reset", status:{…}}` | 403, 405, 500 |
| `/board/piece/{x}/{y}` | GET | – | query `?card_id=N` (optional) | with `card_id`: `{x,y,piece_color,piece,card_id,destinations:[{x,y,capture}]}`; without: `…moves_by_card:[{card_id,name,destinations}]` | 400, 404 |
| `/board/piece/{x}/{y}` | PUT | `X-Token` | `{"to_x":int,"to_y":int,"card_id":int}` | `{message, captured:null\|"S"\|"M", game_over:bool, result:null\|"R"\|"B", win_reason?}` | 400 illegal move/card/coords, 401, 403 not your turn/piece, 404 no piece, 409 game not started |
| `/pass` | POST | `X-Token` | `{"card_id":int}` | `{message, game_over, result}` | 400, 401, 403, 409 (legal moves exist / not started) |
| `/players` | GET | – | – | `[{piece_color, username, joined_at}]` (no tokens) | – |
| `/players/{R\|B}` | PUT | – | `{"username":"string"}` | **201** `{username, piece_color, token}` | 400, 409 seat/name taken, game started or over |
| `/status` | GET | optional `X-Token` | – | `{status, p_turn, result, win_reason, last_change, version, has_legal_moves, can_claim_timeout, idle_seconds, timeout_seconds, consec_passes, players:{R,B}, you}` | – |
| `/timeout` | POST | `X-Token` | – | `{message, result, status:"aborted"}` | 401, 403 (own turn), 409 (timer not expired / not started) |
| `/scoreboard` | GET | – | – | `[{username, wins, losses, draws, games_played}]` sorted by wins | – |

Other codes: `404` unknown endpoint, `405` wrong method, `500` internal error.

Example:
```bash
curl -X PUT  http://localhost/onitama/api/players/R -H "Content-Type: application/json" -d '{"username":"Aiko"}'
curl -X PUT  http://localhost/onitama/api/board/piece/3/1 -H "X-Token: <token>" -H "Content-Type: application/json" -d '{"to_x":3,"to_y":3,"card_id":1}'
```

## 5. Project structure
```
onitama/
├── .htaccess  .gitignore  index.html  README.md
├── api/index.php (+ .htaccess)        REST router
├── lib/dbconnect2.php  db_upass.php   DB connection (2-file pattern)
├── lib/game.php  board.php  players.php
├── sql/schema.sql
├── css/style.css
└── js/onitama.js
```

---

# 🇬🇷 Ελληνικά

## 1. Περιγραφή
Υλοποίηση του επιτραπέζιου παιχνιδιού στρατηγικής **Onitama** για δύο παίκτες (ταμπλό 5×5, 16 κάρτες κίνησης). Όλοι οι κανόνες ελέγχονται στον server (καθαρή PHP 8, χωρίς frameworks) μέσω REST API με JSON· η κατάσταση του παιχνιδιού αποθηκεύεται πλήρως στη MySQL/MariaDB, άρα το παιχνίδι επιβιώνει σε ανανέωση της σελίδας. Το front-end (HTML5, CSS3, jQuery 3 + AJAX) κάνει polling κάθε 2 δευτερόλεπτα και ξαναζωγραφίζει μόνο όταν αλλάζει η `version` της κατάστασης (χωρίς flickering).

Λειτουργίες: κίνηση με κλικ (πιόνι → κάρτα → τετράγωνο) με επισήμανση έγκυρων κινήσεων από τον server · γραμμή εντολών (`MOVE 3,1 TO 3,2 USING TIGER`, `PASS USING TIGER`) · μικρά διαγράμματα κινήσεων από τα διανύσματα κάθε κάρτας · ιστορικό κινήσεων · **μόνιμος πίνακας αποτελεσμάτων** · **timeout 3 λεπτών** · κανόνας πάσο/αδιεξόδου (ισοπαλία μετά από 4 συνεχόμενα πάσο).

Κανόνες: Ο Red (`R`) ξεκινά στη γραμμή `y=1`, ο Blue (`B`) στη `y=5`· κάθε παίκτης έχει 1 Master και 4 Students. Temple Arch: Red `(3,1)`, Blue `(3,5)`. Τα διανύσματα των καρτών αντιστρέφονται για τον Blue. Νίκη με αιχμαλώτιση του Master αντιπάλου (*Stone*) ή με μετακίνηση του Master στο Temple Arch του αντιπάλου (*Stream*). Μετά από κάθε κίνηση η κάρτα που χρησιμοποιήθηκε πάει στο κέντρο (SIDE) και η προηγούμενη κάρτα SIDE περνά στο χέρι του παίκτη.

## 2. Οδηγίες εγκατάστασης
1. **Τοπικά (XAMPP/WAMP):** αντιγράψτε τον φάκελο στο `htdocs/onitama`, ενεργοποιήστε το `mod_rewrite` και `AllowOverride All`.
2. Δημιουργήστε βάση δεδομένων (π.χ. `onitama`, `utf8mb4_bin`) και εισάγετε το `sql/schema.sql`.
3. Συμπληρώστε τα `$DB_USER`, `$DB_PASS`, `$DB_NAME` στο `lib/db_upass.php` (περιλαμβάνεται στο `.gitignore`).
4. Ανοίξτε `http://localhost/onitama/`. Πατήστε μία φορά **Reset game** για να μοιραστούν οι κάρτες και ανοίξτε δεύτερο tab (ή browser): κάθε tab είναι ένας παίκτης.
5. **users.iee.ihu.gr:** ανεβάστε τα αρχεία στο `public_html/onitama`, εισάγετε το schema στη δική σας βάση και ρυθμίστε το `db_upass.php`. Το `lib/dbconnect2.php` εντοπίζει αυτόματα τον server και συνδέεται μέσω Unix socket `/home/student/{user}/mysql/run/mysql.sock` (ή `/home/staff/...`). Αν η διαδρομή δεν εντοπιστεί, ορίστε το `$DB_UNI_ACCOUNT` (π.χ. `it/it21234`).

## 3. Σχήμα βάσης δεδομένων
| Πίνακας | Σκοπός |
|---|---|
| `board_empty` / `board` | Αρχική διάταξη / τρέχον ταμπλό 5×5 |
| `players` | Ένας παίκτης ανά χρώμα: `username`, μυστικό `token` |
| `game_status` | Μία γραμμή: κατάσταση, σειρά παίκτη, αποτέλεσμα, αιτία νίκης, συνεχόμενα πάσο, `version`, `last_action` (χρονόμετρο) |
| `cards_deck` | Οι 16 κάρτες με τα διανύσματα `[dx,dy]` |
| `game_cards` | Οι 5 κάρτες σε παιχνίδι (2 ανά παίκτη + 1 SIDE) |
| `scoreboard` | Νίκες, ήττες, ισοπαλίες, παιχνίδια ανά χρήστη |
| `move_history` | Ιστορικό κινήσεων και πάσο |

## 4. Αναφορά REST API
Ο πίνακας της ενότητας 4 παραπάνω (Endpoint, Method, Headers, Request Body, Response JSON, Error Codes) ισχύει αυτούσιος. Συνοπτικά: τα `PUT /board/piece/{x}/{y}`, `POST /pass`, `POST /timeout` απαιτούν header `X-Token`· το `PUT /players/{R|B}` επιστρέφει `201` με το token· τα σφάλματα έχουν τη μορφή `{"error":"μήνυμα"}` με κωδικούς 400, 401, 403, 404, 405, 409, 500.

## 5. Έλεγχος ασφαλείας
Prepared statements σε όλα τα queries · tokens 128-bit από `random_bytes` που δεν εκτίθενται ποτέ από το `GET /players` · έλεγχος σειράς, ιδιοκτησίας πιονιού, κάρτας στο χέρι και κίνησης αποκλειστικά στον server · συναλλαγές με `SELECT … FOR UPDATE` στη γραμμή `game_status` ώστε δύο ταυτόχρονες κινήσεις να μην συγκρούονται.
