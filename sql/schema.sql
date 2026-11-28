-- ===========================================================================
-- Onitama - MySQL / MariaDB schema  (utf8mb4, utf8mb4_bin)
-- On users.iee.ihu.gr the database already exists: skip the next two lines.
-- ===========================================================================
-- CREATE DATABASE IF NOT EXISTS onitama CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;
-- USE onitama;

SET NAMES utf8mb4;

-- ---------------------------------------------------------------- board ----
-- One row per square. piece_color / piece are NULL on empty squares.
CREATE TABLE IF NOT EXISTS board_empty (
  x           TINYINT UNSIGNED NOT NULL,
  y           TINYINT UNSIGNED NOT NULL,
  piece_color ENUM('R','B') NULL DEFAULT NULL,
  piece       ENUM('S','M') NULL DEFAULT NULL,
  PRIMARY KEY (x, y)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS board LIKE board_empty;

-- Initial position (template used by every reset).
INSERT IGNORE INTO board_empty (x, y, piece_color, piece) VALUES
 (1,1,'R','S'),(2,1,'R','S'),(3,1,'R','M'),(4,1,'R','S'),(5,1,'R','S'),
 (1,2,NULL,NULL),(2,2,NULL,NULL),(3,2,NULL,NULL),(4,2,NULL,NULL),(5,2,NULL,NULL),
 (1,3,NULL,NULL),(2,3,NULL,NULL),(3,3,NULL,NULL),(4,3,NULL,NULL),(5,3,NULL,NULL),
 (1,4,NULL,NULL),(2,4,NULL,NULL),(3,4,NULL,NULL),(4,4,NULL,NULL),(5,4,NULL,NULL),
 (1,5,'B','S'),(2,5,'B','S'),(3,5,'B','M'),(4,5,'B','S'),(5,5,'B','S');

INSERT IGNORE INTO board (x, y, piece_color, piece) SELECT x, y, piece_color, piece FROM board_empty;

-- -------------------------------------------------------------- players ----
CREATE TABLE IF NOT EXISTS players (
  piece_color ENUM('R','B') NOT NULL,
  username    VARCHAR(30)   NOT NULL,
  token       CHAR(32)      NOT NULL,
  joined_at   DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (piece_color),
  UNIQUE KEY uq_players_token (token)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- ---------------------------------------------------------- game_status ----
-- Single row (id = 1). `version` increases on every change so that clients
-- can poll cheaply and reload the board only when something happened.
CREATE TABLE IF NOT EXISTS game_status (
  id            TINYINT UNSIGNED NOT NULL,
  status        ENUM('not active','initialized','started','ended','aborted') NOT NULL DEFAULT 'not active',
  p_turn        ENUM('R','B') NOT NULL DEFAULT 'R',
  result        ENUM('R','B','D') NULL DEFAULT NULL,
  win_reason    VARCHAR(20) NULL DEFAULT NULL,      -- stone | stream | timeout | deadlock
  consec_passes TINYINT UNSIGNED NOT NULL DEFAULT 0,
  version       INT UNSIGNED NOT NULL DEFAULT 0,
  last_change   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_action   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,   -- turn timer reference
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

INSERT IGNORE INTO game_status (id, status, p_turn) VALUES (1, 'not active', 'R');

-- ----------------------------------------------------------- cards_deck ----
-- moves = JSON array of [dx, dy] seen from Red's side (Red moves towards +y).
CREATE TABLE IF NOT EXISTS cards_deck (
  card_id TINYINT UNSIGNED NOT NULL,
  name    VARCHAR(20)  NOT NULL,
  moves   VARCHAR(120) NOT NULL,
  PRIMARY KEY (card_id),
  UNIQUE KEY uq_cards_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

INSERT IGNORE INTO cards_deck (card_id, name, moves) VALUES
 (1,  'Tiger',    '[[0,2],[0,-1]]'),
 (2,  'Dragon',   '[[-2,1],[2,1],[-1,-1],[1,-1]]'),
 (3,  'Frog',     '[[-2,0],[-1,1],[1,-1]]'),
 (4,  'Rabbit',   '[[-1,-1],[1,1],[2,0]]'),
 (5,  'Crab',     '[[-2,0],[0,1],[2,0]]'),
 (6,  'Elephant', '[[-1,1],[-1,0],[1,1],[1,0]]'),
 (7,  'Goose',    '[[-1,1],[-1,0],[1,0],[1,-1]]'),
 (8,  'Rooster',  '[[-1,-1],[-1,0],[1,0],[1,1]]'),
 (9,  'Monkey',   '[[-1,1],[1,1],[-1,-1],[1,-1]]'),
 (10, 'Mantis',   '[[-1,1],[1,1],[0,-1]]'),
 (11, 'Horse',    '[[-1,0],[0,1],[0,-1]]'),
 (12, 'Ox',       '[[0,1],[1,0],[0,-1]]'),
 (13, 'Crane',    '[[0,1],[-1,-1],[1,-1]]'),
 (14, 'Boar',     '[[-1,0],[0,1],[1,0]]'),
 (15, 'Eel',      '[[-1,1],[-1,-1],[1,0]]'),
 (16, 'Cobra',    '[[-1,0],[1,1],[1,-1]]');

-- ------------------------------------------------------------ game_cards ----
-- The 5 cards in play: 2 per hand + 1 side card. Rows are rewritten on reset.
CREATE TABLE IF NOT EXISTS game_cards (
  location ENUM('R_HAND','B_HAND','SIDE') NOT NULL,
  slot     TINYINT UNSIGNED NOT NULL,
  card_id  TINYINT UNSIGNED NOT NULL,
  PRIMARY KEY (location, slot),
  KEY idx_game_cards_card (card_id),
  CONSTRAINT fk_game_cards_card FOREIGN KEY (card_id) REFERENCES cards_deck (card_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- ------------------------------------------------------------ scoreboard ----
CREATE TABLE IF NOT EXISTS scoreboard (
  username     VARCHAR(30) NOT NULL,
  wins         INT UNSIGNED NOT NULL DEFAULT 0,
  losses       INT UNSIGNED NOT NULL DEFAULT 0,
  draws        INT UNSIGNED NOT NULL DEFAULT 0,
  games_played INT UNSIGNED NOT NULL DEFAULT 0,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (username)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- ---------------------------------------------------------- move_history ----
CREATE TABLE IF NOT EXISTS move_history (
  id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  move_no      INT UNSIGNED NOT NULL,
  player_color ENUM('R','B') NOT NULL,
  action       ENUM('move','pass') NOT NULL DEFAULT 'move',
  from_x       TINYINT UNSIGNED NULL,
  from_y       TINYINT UNSIGNED NULL,
  to_x         TINYINT UNSIGNED NULL,
  to_y         TINYINT UNSIGNED NULL,
  card_id      TINYINT UNSIGNED NOT NULL,
  piece        ENUM('S','M') NULL,
  captured     ENUM('S','M') NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_history_moveno (move_no),
  CONSTRAINT fk_history_card FOREIGN KEY (card_id) REFERENCES cards_deck (card_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- game_cards is empty until the first reset: POST /api/reset deals the cards.
