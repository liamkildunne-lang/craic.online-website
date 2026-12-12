-- Craic Online database (SQLite). Created automatically the first time the site runs.

CREATE TABLE IF NOT EXISTS users (
  id            INTEGER PRIMARY KEY AUTOINCREMENT,
  name          TEXT NOT NULL,
  email         TEXT NOT NULL UNIQUE COLLATE NOCASE,
  password_hash TEXT NOT NULL,
  verified_at   INTEGER,
  created_at    INTEGER NOT NULL
);

-- One-time links sent by email: 'verify' (confirm the address) and 'reset' (new password).
CREATE TABLE IF NOT EXISTS tokens (
  token      TEXT PRIMARY KEY,
  user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  kind       TEXT NOT NULL,
  expires_at INTEGER NOT NULL
);

-- One rating per person per pub (they can change it). Scores are 1-10, price is what a pint cost.
CREATE TABLE IF NOT EXISTS ratings (
  user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  pub_id     TEXT NOT NULL,
  pint       INTEGER NOT NULL,
  atmosphere INTEGER NOT NULL,
  food_staff INTEGER NOT NULL,
  craic      INTEGER NOT NULL,
  price      REAL,
  comment    TEXT,
  at         INTEGER NOT NULL,
  PRIMARY KEY (user_id, pub_id)
);

-- Craic Bar reports: one per person per pub per craic night (6am to 6am); a new tap replaces it.
CREATE TABLE IF NOT EXISTS craic_votes (
  user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  pub_id  TEXT NOT NULL,
  night   TEXT NOT NULL,
  level   INTEGER NOT NULL,
  at      INTEGER NOT NULL,
  PRIMARY KEY (user_id, pub_id, night)
);

-- "I've been here" visits.
CREATE TABLE IF NOT EXISTS visits (
  id      INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  pub_id  TEXT NOT NULL,
  day     TEXT NOT NULL,
  note    TEXT,
  at      INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS visits_user ON visits(user_id, pub_id);

-- Request counter for rate limiting (sign-in attempts, emails sent).
CREATE TABLE IF NOT EXISTS hits (
  k  TEXT NOT NULL,
  at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS hits_k ON hits(k, at);

-- Contact form messages are kept here too (and are the only copy until email is set up).
CREATE TABLE IF NOT EXISTS messages (
  id      INTEGER PRIMARY KEY AUTOINCREMENT,
  name    TEXT,
  email   TEXT NOT NULL,
  message TEXT NOT NULL,
  emailed INTEGER NOT NULL DEFAULT 0,
  at      INTEGER NOT NULL
);
