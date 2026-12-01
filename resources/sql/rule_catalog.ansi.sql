-- =====================================================================
-- Antevemus.ASpecification - relational rule catalog (reference DDL)
-- =====================================================================
-- Read by Antevemus\ASpecification\Engine\PdoRuleCatalog (since 1.5.0;
-- English vocabulary since 1.7.0, only English since 2.0.0). 2.4.0
-- (forward 041) added business_rule.spec_json; PdoRuleCatalog reads it
-- when told so (columns: PdoRuleCatalog::COLUMNS_SINCE_2_4), so that a
-- table created by an earlier DDL keeps working untouched. The additive
-- migration for such a table is at the end of this header, followed by
-- the optional migration 2.13.0 (forward 060) of the audited writes:
-- the version of a rule and its history, written by RuleCatalogEditor,
-- and by the optional migration 2.17.0 (forward 066): the description of
-- a document requirement group.
--
-- Portable ANSI SQL: no schema, no dialect types, unquoted identifiers.
-- Only the columns the engine reads are declared; a consumer table may
-- carry more (audit columns, foreign keys to product and plan tables,
-- identity/serial keys) and may live in any schema, passed to
-- PdoRuleCatalog through its constructor together with the table names
-- and, when they differ from the ones below, the column names ($columns,
-- canonical column => real column).
--
-- Tables: business_rule, document_requirement_group and
-- document_requirement. Conventions:
--   active                  'Y' or 'N'; only 'Y' rows are read
--   scope (rule)            NULL or empty = global rule (every scope)
--   scenario                NULL or empty = whole scope; otherwise exact match
--   product_code/plan_code  NULL or empty = no restriction (RN-17)
--   valid_from/valid_until  NULL = open bound; ISO dates (YYYY-MM-DD)
--   parameters              JSON object as text (NULL = no parameters);
--                           applicability keys inside it are ignored
--   violation_action        block | warn | log
--   requirement_mode        all | any | one_of_set (any/one_of_set need a set)
--   spec_json               the body of a rule written as a specification by
--                           SpecificationCodec ({"v": 1, "spec": {...}}), read
--                           instead of the handler of rule_type; NULL = the
--                           handler of rule_type builds the rule. VARCHAR(4000)
--                           for portability, as the JSON columns of the other
--                           reference DDLs: widen it to TEXT/CLOB for larger
--                           specifications
--
-- Tables created with the Portuguese schema of 1.5.0/1.6.x (regra_negocio,
-- grupo_documento_obrigatorio, grupo_documento_obrigatorio_tipo) are read
-- by name through PdoRuleCatalog::legacyPortugueseTables() and
-- PdoRuleCatalog::legacyPortugueseColumns(); since 2.0.0 their action
-- values must be English (bloquear, alertar and apenas_log are refused).
-- UPGRADE-2.0.md has the SQL that copies such tables into this DDL, or
-- updates them in place.
--
-- Additive migration to 2.4.0 (forward 041), for a business_rule table
-- created by an earlier DDL. Nothing changes for an application that does
-- not run it: without the column no rule has a serialized body. Run it once
-- (PostgreSQL, MySQL, MariaDB and SQLite accept it), then pass
-- columns: PdoRuleCatalog::COLUMNS_SINCE_2_4:
--
--   ALTER TABLE business_rule ADD COLUMN spec_json VARCHAR(4000);
--
-- Additive migration 2.13.0 (forward 060): audited, versioned writes.
-- RuleCatalogEditor, through PdoRuleCatalogStore, writes business_rule
-- and keeps every version of a rule in business_rule_change: one row per
-- version, with the full photo of the rule (snapshot, the canonical JSON
-- of RuleSnapshot), its hash ('sha256:' and 64 hexadecimal digits), the
-- kind of the change, the columns it changed (canonical names, in
-- alphabetical order, separated by commas; NULL for baseline and
-- create), the reason, the origin, the instant and the actor. Optional:
-- nothing of the library changes for an application that does not run
-- it, and the tables below stay as they are. Run it once, on a table of
-- this DDL or of an earlier one (PostgreSQL, MySQL 8.0.16+, MariaDB and
-- SQLite accept the column CHECK of ADD COLUMN), then read the version
-- with columns: PdoRuleCatalog::COLUMNS_SINCE_2_13 and write through
-- PdoRuleCatalogStore::forCatalog(). Every existing rule gets version 1
-- and no history: RuleCatalogEditor::adopt(), or its first change
-- through the editor, records its baseline. snapshot is TEXT, as the JSON
-- columns of state_machine.ansi.sql (CLOB on Oracle):
--
--   ALTER TABLE business_rule ADD COLUMN version INTEGER DEFAULT 1 NOT NULL CHECK (version >= 1);
--
--   CREATE TABLE IF NOT EXISTS business_rule_change (
--       change_id                VARCHAR(26)    NOT NULL,
--       rule_code                VARCHAR(80)    NOT NULL,
--       version                  INTEGER        NOT NULL,
--       change_kind              VARCHAR(20)    NOT NULL,
--       snapshot                 TEXT           NOT NULL,
--       snapshot_hash            VARCHAR(71)    NOT NULL,
--       changed_fields           VARCHAR(2000),
--       reason                   VARCHAR(1000)  NOT NULL,
--       origin                   VARCHAR(20)    NOT NULL,
--       changed_at               VARCHAR(26)    NOT NULL,
--       changed_by               VARCHAR(120),
--       CONSTRAINT pk_business_rule_change PRIMARY KEY (change_id),
--       CONSTRAINT uq_brc_version UNIQUE (rule_code, version),
--       CONSTRAINT chk_brc_version CHECK (version >= 1),
--       CONSTRAINT chk_brc_kind CHECK (change_kind IN ('baseline', 'create', 'update', 'activate', 'deactivate'))
--   );
--
-- Conventions of business_rule_change (those of feature_flags.ansi.sql):
-- change_id is a ULID written by the library; changed_at is UTC as
-- 'YYYY-MM-DD HH:MM:SS.ffffff'; origin is ui | migration | script, or the
-- application's own; changed_by is the actor given by the application
-- (NULL = a script without a user). The history is append-only: the
-- library writes one row per version, in the transaction of the change,
-- and never updates nor deletes it; RuleCatalogEditor::findDrift() lists
-- the rules whose row is not the photo of its last version (an UPDATE by
-- hand). A trigger that makes the history append-only, or that forbids
-- writing business_rule outside the editor, is not portable: see the
-- PostgreSQL example of the header of feature_flags.ansi.sql.
--
-- Additive migration 2.17.0 (forward 066): the description of a document
-- requirement group, the label an application shows for a pending
-- document. Optional: nothing of the library changes for an application
-- that does not run it, and the tables below stay as they are. Run it
-- once, on a table of this DDL or of an earlier one (PostgreSQL, MySQL,
-- MariaDB and SQLite accept it), then pass
-- columns: PdoRuleCatalog::COLUMNS_SINCE_2_17 (merged with any other
-- mapping): every document requirement read carries the description of
-- its group (DocumentRuleDefinition::getGroupDescription(); NULL or empty
-- = none). A table that already has the column under another name maps
-- it with ['group_description' => '<real column>']:
--
--   ALTER TABLE document_requirement_group ADD COLUMN description VARCHAR(255);
--
-- Additive migration 2.17.0 (forward 067): audited, versioned writes to
-- the document requirement matrix. DocumentRequirementEditor, through
-- PdoDocumentRequirementStore, writes document_requirement_group and
-- document_requirement and keeps every version of a group or of a
-- requirement in document_requirement_change, in the shape of
-- business_rule_change: one row per version, with the full photo of the
-- row (snapshot, the canonical JSON of DocumentRequirementSnapshot; a
-- requirement carries the code, the scope and the scenario of its group),
-- its hash, the kind of the change, the columns it changed (NULL for
-- baseline), the reason, the origin, the instant and the actor.
-- entity_kind is group or requirement; entity_key is the code of the
-- group, or the natural key of the requirement as the JSON array of the
-- group code, the document type code and the alternative set code
-- (["rent_docs","RG",null]: DocumentRequirementKey::toString()), never
-- its numeric id. Optional: nothing of the library changes for an
-- application that does not run it (PdoRuleCatalog reads the matrix with
-- the same SQL), and it is independent of the migration 2.13.0. Run it
-- once (PostgreSQL, MySQL 8.0.16+, MariaDB and SQLite accept the column
-- CHECK of ADD COLUMN), then write through
-- PdoDocumentRequirementStore::forCatalog(). Every existing row gets
-- version 1 and no history: DocumentRequirementEditor::adopt(), or its
-- first change through the editor, records its baseline. With the
-- description of a group mapped (the migration 2.17.0 of forward 066,
-- above), the editor also keeps and changes it; mapped after the history
-- exists, raise the version of the groups that have a description
-- (... SET version = version + 1 WHERE description IS NOT NULL), then
-- adopt() records their baselines with it:
--
--   ALTER TABLE document_requirement_group ADD COLUMN version INTEGER DEFAULT 1 NOT NULL CHECK (version >= 1);
--
--   ALTER TABLE document_requirement ADD COLUMN version INTEGER DEFAULT 1 NOT NULL CHECK (version >= 1);
--
--   CREATE TABLE IF NOT EXISTS document_requirement_change (
--       change_id                VARCHAR(26)    NOT NULL,
--       entity_kind              VARCHAR(20)    NOT NULL,
--       entity_key               VARCHAR(400)   NOT NULL,
--       version                  INTEGER        NOT NULL,
--       change_kind              VARCHAR(20)    NOT NULL,
--       snapshot                 TEXT           NOT NULL,
--       snapshot_hash            VARCHAR(71)    NOT NULL,
--       changed_fields           VARCHAR(2000),
--       reason                   VARCHAR(1000)  NOT NULL,
--       origin                   VARCHAR(20)    NOT NULL,
--       changed_at               VARCHAR(26)    NOT NULL,
--       changed_by               VARCHAR(120),
--       CONSTRAINT pk_document_requirement_change PRIMARY KEY (change_id),
--       CONSTRAINT uq_drc_version UNIQUE (entity_kind, entity_key, version),
--       CONSTRAINT chk_drc_version CHECK (version >= 1),
--       CONSTRAINT chk_drc_entity CHECK (entity_kind IN ('group', 'requirement')),
--       CONSTRAINT chk_drc_kind CHECK (change_kind IN ('baseline', 'update', 'activate', 'deactivate'))
--   );
--
-- The conventions of business_rule_change hold (ULID, UTC instant,
-- origin, actor, append-only, findDrift() as the portable safety net).
-- The effective state of a requirement is its own AND the one of its
-- group: switching a group off writes no revision of its requirements.
-- The editor never creates nor deletes a row of the matrix, and never
-- changes the code, scope or scenario of a group nor the group, document
-- type or alternative set of a requirement: those come by a migration of
-- the application, then adopt(). A NULL alternative_set_code is not
-- unique in most databases (uq_dr): the store refuses a key held by two
-- rows instead of writing either.
-- =====================================================================

CREATE TABLE business_rule (
    code                     VARCHAR(80)    NOT NULL,
    name                     VARCHAR(200)   NOT NULL,
    description              VARCHAR(2000),
    rule_type                VARCHAR(80)    NOT NULL,
    violation_action         VARCHAR(20)    DEFAULT 'block' NOT NULL,
    int_value                INTEGER,
    decimal_value            NUMERIC(14,4),
    text_value               VARCHAR(2000),
    legal_basis              VARCHAR(255),
    violation_message        VARCHAR(2000),
    condition_expression     VARCHAR(255),
    priority                 INTEGER        DEFAULT 0 NOT NULL,
    scope                    VARCHAR(80),
    scenario                 VARCHAR(80),
    parameters               VARCHAR(4000),
    product_code             VARCHAR(40),
    plan_code                VARCHAR(40),
    valid_from               DATE,
    valid_until              DATE,
    active                   CHAR(1)        DEFAULT 'Y' NOT NULL,
    spec_json                VARCHAR(4000),
    CONSTRAINT pk_business_rule PRIMARY KEY (code),
    CONSTRAINT chk_business_rule_active CHECK (active IN ('Y', 'N')),
    CONSTRAINT chk_business_rule_action CHECK (violation_action IN ('block', 'warn', 'log')),
    CONSTRAINT chk_business_rule_plan CHECK (plan_code IS NULL OR product_code IS NOT NULL),
    CONSTRAINT chk_business_rule_validity CHECK (
        valid_until IS NULL OR valid_from IS NULL OR valid_until >= valid_from
    )
);

CREATE INDEX idx_business_rule_scope ON business_rule (scope, scenario);

CREATE TABLE document_requirement_group (
    id                       BIGINT         NOT NULL,
    code                     VARCHAR(80)    NOT NULL,
    scope                    VARCHAR(40)    NOT NULL,
    scenario                 VARCHAR(80),
    sort_order               INTEGER        DEFAULT 0 NOT NULL,
    active                   CHAR(1)        DEFAULT 'Y' NOT NULL,
    CONSTRAINT pk_document_requirement_group PRIMARY KEY (id),
    CONSTRAINT uq_document_requirement_group UNIQUE (code),
    CONSTRAINT chk_drg_active CHECK (active IN ('Y', 'N'))
);

CREATE INDEX idx_drg_scope ON document_requirement_group (scope, scenario);

CREATE TABLE document_requirement (
    id                       BIGINT         NOT NULL,
    group_id                 BIGINT         NOT NULL,
    document_type_code       VARCHAR(50)    NOT NULL,
    requirement_mode         VARCHAR(20)    DEFAULT 'all' NOT NULL,
    alternative_set_code     VARCHAR(40),
    condition_expression     VARCHAR(255),
    sort_order               INTEGER        DEFAULT 0 NOT NULL,
    active                   CHAR(1)        DEFAULT 'Y' NOT NULL,
    CONSTRAINT pk_document_requirement PRIMARY KEY (id),
    CONSTRAINT fk_dr_group FOREIGN KEY (group_id)
        REFERENCES document_requirement_group (id) ON DELETE CASCADE,
    CONSTRAINT uq_dr UNIQUE (group_id, document_type_code, alternative_set_code),
    CONSTRAINT chk_dr_active CHECK (active IN ('Y', 'N')),
    CONSTRAINT chk_dr_mode CHECK (requirement_mode IN ('all', 'any', 'one_of_set')),
    CONSTRAINT chk_dr_set CHECK (requirement_mode = 'all' OR alternative_set_code IS NOT NULL)
);

CREATE INDEX idx_dr_group ON document_requirement (group_id);
