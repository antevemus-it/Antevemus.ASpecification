-- =====================================================================
-- Antevemus.ASpecification - audit trail of the audited entities
-- (reference DDL)
-- =====================================================================
-- Since 2.20.0 (forward 070, D6). Additive: nothing else of the library
-- reads or writes this table, and a database without it answers as on
-- 2.19.0. It is needed only by an application that keeps the trail of
-- its #[Audited] entities over PDO
-- (`$repository->withAuditTrail(new PdoAuditTrail($pdo))`).
--
-- audit_trail is written and read by
-- Antevemus\ASpecification\Auditing\PdoAuditTrail: one row per change
-- record, that is, per write of one row of an audited entity (insert,
-- update with at least one changed column, delete or soft removal).
-- Append-only: the library never updates nor deletes a row; how long the
-- trail is kept is the application's decision.
--
-- Portable SQL: no schema, no dialect types, unquoted lowercase
-- identifiers, a PRIMARY KEY and a UNIQUE constraint (the lookup index:
-- a constraint, so that it is part of CREATE TABLE in every database;
-- MySQL has no CREATE INDEX IF NOT EXISTS). The script is idempotent:
-- the statement is CREATE TABLE IF NOT EXISTS (the one construct outside
-- the ANSI core, accepted by PostgreSQL, MySQL/MariaDB and SQLite).
--
-- A consumer table may carry more columns, have other names and live in
-- any schema, given to PdoAuditTrail together with the table name and
-- the column map (columns: canonical name => real name).
--
-- Conventions:
--   audit_id      ULID of the record (time first: its order is the
--                 recording order)
--   entity_class  mapped class of the entity
--   table_name    table of the row
--   entity_id     text of the identifier of the row, as stored
--   operation     insert | update | delete
--   changes       JSON: column => {"old": ..., "new": ...} (insert: only
--                 new; delete: only old; update: both, changed columns
--                 only); a binary value is {"$base64": "..."}
--   actor         who wrote (IAuditActorProvider), NULL when unknown
--   context       JSON object of strings (tenant, request, ...), or NULL
--   occurred_at   instant of the write, UTC, 'YYYY-MM-DD HH:MM:SS.ffffff'
--
-- Lookup index:
--   uq_audit_trail_entity   (entity_class, entity_id, occurred_at,
--                           audit_id): the history of one row, oldest
--                           first (PdoAuditTrail::recordsOf())
-- =====================================================================

CREATE TABLE IF NOT EXISTS audit_trail (
    audit_id                 VARCHAR(26)    NOT NULL,
    entity_class             VARCHAR(255)   NOT NULL,
    table_name               VARCHAR(128)   NOT NULL,
    entity_id                VARCHAR(190)   NOT NULL,
    operation                VARCHAR(10)    NOT NULL,
    changes                  TEXT           NOT NULL,
    actor                    VARCHAR(190),
    context                  TEXT,
    occurred_at              VARCHAR(26)    NOT NULL,
    CONSTRAINT pk_audit_trail PRIMARY KEY (audit_id),
    CONSTRAINT uq_audit_trail_entity UNIQUE (entity_class, entity_id, occurred_at, audit_id)
);
