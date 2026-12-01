-- =====================================================================
-- Antevemus.ASpecification - rate limit counters (reference DDL)
-- =====================================================================
-- Since 2.19.0 (forward 069, D4). Additive: nothing else of the library
-- reads or writes this table, and a database without it answers as on
-- 2.18.0. It is needed only by an application that counts its rate
-- limits over PDO (`new PdoRateLimitStore($pdo)`).
--
-- rate_limit_counter is written and read by
-- Antevemus\ASpecification\RateLimiting\PdoRateLimitStore: one row per
-- key and fixed window, the operations counted in it and the end of the
-- window. One table serves every policy of the application. A key is a
-- hash (HmacRateLimitKeyHasher: 64 hexadecimal characters) of the
-- policy, the rule, the partition and an HMAC of the value of the
-- partition: no address, login or phone number is ever stored in clear.
--
-- Portable SQL: no schema, no dialect types, unquoted lowercase
-- identifiers, a PRIMARY KEY and a UNIQUE constraint (the index of the
-- retention: a constraint, so that it is part of CREATE TABLE in every
-- database). The script is idempotent: the statement is CREATE TABLE IF
-- NOT EXISTS (the one construct outside the ANSI core, accepted by
-- PostgreSQL, MySQL/MariaDB and SQLite).
--
-- A consumer table may carry more columns, have other names and live in
-- any schema, given to PdoRateLimitStore together with the table name and
-- the column map (columns: canonical name => real name).
--
-- Conventions:
--   counter_key        the key of the counter (at most 64 printable ASCII
--                      characters); keys that differ only by case are
--                      the same on MySQL and MariaDB (the keys of
--                      HmacRateLimitKeyHasher are lower case)
--   window_start       start of the fixed window, Unix seconds (aligned:
--                      a multiple of the length of the window)
--   hits               operations counted in the window
--   expires_at         end of the window (window_start + its length),
--                      Unix seconds: once it is past, the row is never
--                      read again and the retention removes it
--
-- Lookup indexes:
--   pk_rate_limit_counter   (counter_key, window_start): the counter of
--                           one key in one window (every increment)
--   uq_rate_limit_expires   (expires_at, counter_key, window_start): the
--                           retention, the earliest end first
--                           (PdoRateLimitStore::purgeBefore())
-- =====================================================================

CREATE TABLE IF NOT EXISTS rate_limit_counter (
    counter_key              VARCHAR(64)    NOT NULL,
    window_start             BIGINT         NOT NULL,
    hits                     INTEGER        NOT NULL,
    expires_at               BIGINT         NOT NULL,
    CONSTRAINT pk_rate_limit_counter PRIMARY KEY (counter_key, window_start),
    CONSTRAINT uq_rate_limit_expires UNIQUE (expires_at, counter_key, window_start)
);
