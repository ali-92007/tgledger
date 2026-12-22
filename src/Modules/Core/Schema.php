<?php
declare(strict_types=1);

namespace App\Modules\Core;

/** SQL for the Core module. Add new migrations as new keys; never edit applied ones. */
final class Schema
{
    /** @return array<string,array{sqlite:string,mysql:string}> */
    public static function migrations(): array
    {
        return [
            'core_001_init' => ['sqlite' => <<<'SQL'
CREATE TABLE users (
    id INTEGER PRIMARY KEY,                 -- Telegram user id
    first_name TEXT NOT NULL DEFAULT '',
    last_name TEXT NOT NULL DEFAULT '',
    username TEXT,
    started INTEGER NOT NULL DEFAULT 0,     -- opened a private chat (we can DM)
    onboarded INTEGER NOT NULL DEFAULT 0,
    invited INTEGER NOT NULL DEFAULT 0,     -- joined through a friend's invite link
    plan TEXT NOT NULL DEFAULT 'free',      -- reserved for a future paid-plans module
    plan_expires_at INTEGER,
    created_at INTEGER NOT NULL
);

CREATE TABLE contacts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id),
    name TEXT NOT NULL,
    name_norm TEXT NOT NULL,
    note TEXT,
    linked_user_id INTEGER REFERENCES users(id),   -- the friend's own Telegram account
    notify INTEGER NOT NULL DEFAULT 1,             -- DM the friend on every new entry
    archived_at INTEGER,
    created_at INTEGER NOT NULL
);
CREATE UNIQUE INDEX ux_contacts_name ON contacts(user_id, name_norm) WHERE archived_at IS NULL;
CREATE INDEX ix_contacts_linked ON contacts(linked_user_id);

-- delta > 0 : contact owes the owner more ("add"), delta < 0 : owes less ("sub")
CREATE TABLE transactions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id),
    contact_id INTEGER NOT NULL REFERENCES contacts(id),
    type TEXT NOT NULL CHECK (type IN ('add','sub')),
    delta INTEGER NOT NULL,
    reason TEXT,
    source TEXT NOT NULL DEFAULT 'manual',   -- manual | claim | (invoice ...)
    claim_id INTEGER,
    ref_type TEXT,                           -- hook for future modules (invoice, plan ...)
    ref_id INTEGER,
    created_by INTEGER,
    created_at INTEGER NOT NULL,
    voided_at INTEGER
);
CREATE INDEX ix_tx_contact ON transactions(contact_id, id);
CREATE INDEX ix_tx_user ON transactions(user_id, id);

CREATE TABLE claims (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    claimant_id INTEGER NOT NULL REFERENCES users(id),
    owner_id INTEGER NOT NULL REFERENCES users(id),
    contact_id INTEGER NOT NULL REFERENCES contacts(id),
    type TEXT NOT NULL DEFAULT 'sub',
    amount INTEGER NOT NULL,
    reason TEXT,
    status TEXT NOT NULL DEFAULT 'pending',  -- pending | approved | rejected
    tx_id INTEGER,
    created_at INTEGER NOT NULL,
    resolved_at INTEGER
);
CREATE INDEX ix_claims_owner ON claims(owner_id, status);

CREATE TABLE invites (
    token TEXT PRIMARY KEY,
    owner_id INTEGER NOT NULL REFERENCES users(id),
    contact_id INTEGER NOT NULL REFERENCES contacts(id),
    created_at INTEGER NOT NULL,
    expires_at INTEGER NOT NULL,
    used_by INTEGER,
    used_at INTEGER
);

CREATE TABLE bindings (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id),
    chat_id INTEGER NOT NULL,
    thread_id INTEGER NOT NULL DEFAULT 0,    -- forum topic id, 0 = whole group
    title TEXT,
    created_at INTEGER NOT NULL,
    UNIQUE (user_id, chat_id, thread_id)
);

CREATE TABLE states (
    user_id INTEGER NOT NULL,
    chat_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    data TEXT NOT NULL DEFAULT '{}',
    expires_at INTEGER NOT NULL,
    PRIMARY KEY (user_id, chat_id)
);

CREATE TABLE seen_updates (update_id INTEGER PRIMARY KEY);
CREATE TABLE kv (k TEXT PRIMARY KEY, v TEXT);
SQL, 'mysql' => self::mysqlInit()],
            'core_002_settlements' => ['sqlite' => <<<'SQL'
-- A settlement closes the current (open) period of one person's account: all open rows get settlement_id.
CREATE TABLE settlements (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id),
    contact_id INTEGER NOT NULL REFERENCES contacts(id),
    title TEXT NOT NULL,
    tx_count INTEGER NOT NULL DEFAULT 0,
    total_add INTEGER NOT NULL DEFAULT 0,
    total_sub INTEGER NOT NULL DEFAULT 0,
    first_at INTEGER,
    last_at INTEGER,
    created_at INTEGER NOT NULL
);
CREATE INDEX ix_settle_contact ON settlements(contact_id, id);
ALTER TABLE transactions ADD COLUMN settlement_id INTEGER;
CREATE INDEX ix_tx_open ON transactions(contact_id, settlement_id);
SQL, 'mysql' => <<<'SQL'
CREATE TABLE settlements (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    contact_id BIGINT NOT NULL,
    title VARCHAR(200) NOT NULL,
    tx_count INT NOT NULL DEFAULT 0,
    total_add BIGINT NOT NULL DEFAULT 0,
    total_sub BIGINT NOT NULL DEFAULT 0,
    first_at BIGINT NULL,
    last_at BIGINT NULL,
    created_at BIGINT NOT NULL,
    KEY ix_settle_contact (contact_id, id),
    CONSTRAINT fk_settle_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_settle_contact FOREIGN KEY (contact_id) REFERENCES contacts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE transactions ADD COLUMN settlement_id BIGINT NULL;
CREATE INDEX ix_tx_open ON transactions(contact_id, settlement_id);
SQL],
            'core_003_installments' => ['sqlite' => <<<'SQL'
-- A plan = loan / cheque / debt. contact_id is optional: users can also track their own plans.
-- direction: 'lent' = others owe me · 'borrowed' = I owe.
CREATE TABLE plans (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id),
    contact_id INTEGER REFERENCES contacts(id),
    kind TEXT NOT NULL DEFAULT 'loan',            -- loan | cheque | debt
    direction TEXT NOT NULL DEFAULT 'lent',
    title TEXT NOT NULL,
    total INTEGER NOT NULL,
    n_parts INTEGER NOT NULL,
    remind_before INTEGER NOT NULL DEFAULT 1,     -- days before the due date to start reminding
    shared INTEGER NOT NULL DEFAULT 1,            -- linked friend may see it
    in_ledger INTEGER NOT NULL DEFAULT 0,         -- mirrored into the person's running account
    ref_no TEXT,                                  -- cheque number etc.
    note TEXT,
    created_at INTEGER NOT NULL,
    closed_at INTEGER,
    cancelled_at INTEGER
);
CREATE INDEX ix_plans_user ON plans(user_id, id);
CREATE INDEX ix_plans_contact ON plans(contact_id);

CREATE TABLE installments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    plan_id INTEGER NOT NULL REFERENCES plans(id),
    seq INTEGER NOT NULL,
    due_date TEXT NOT NULL,                       -- Gregorian YYYY-MM-DD (Tehran calendar day)
    amount INTEGER NOT NULL,
    status TEXT NOT NULL DEFAULT 'pending',       -- pending | claimed | paid
    claimed_by INTEGER,
    claimed_at INTEGER,
    paid_at INTEGER,
    tx_id INTEGER,
    last_reminded TEXT,
    reminder_count INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX ix_inst_plan ON installments(plan_id, seq);
CREATE INDEX ix_inst_due ON installments(status, due_date);
SQL, 'mysql' => <<<'SQL'
CREATE TABLE plans (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    contact_id BIGINT NULL,
    kind VARCHAR(16) NOT NULL DEFAULT 'loan',
    direction VARCHAR(16) NOT NULL DEFAULT 'lent',
    title VARCHAR(200) NOT NULL,
    total BIGINT NOT NULL,
    n_parts INT NOT NULL,
    remind_before INT NOT NULL DEFAULT 1,
    shared TINYINT NOT NULL DEFAULT 1,
    in_ledger TINYINT NOT NULL DEFAULT 0,
    ref_no VARCHAR(100) NULL,
    note TEXT NULL,
    created_at BIGINT NOT NULL,
    closed_at BIGINT NULL,
    cancelled_at BIGINT NULL,
    KEY ix_plans_user (user_id, id),
    KEY ix_plans_contact (contact_id),
    CONSTRAINT fk_plans_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_plans_contact FOREIGN KEY (contact_id) REFERENCES contacts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE installments (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    plan_id BIGINT NOT NULL,
    seq INT NOT NULL,
    due_date VARCHAR(10) NOT NULL,
    amount BIGINT NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'pending',
    claimed_by BIGINT NULL,
    claimed_at BIGINT NULL,
    paid_at BIGINT NULL,
    tx_id BIGINT NULL,
    last_reminded VARCHAR(10) NULL,
    reminder_count INT NOT NULL DEFAULT 0,
    KEY ix_inst_plan (plan_id, seq),
    KEY ix_inst_due (status, due_date),
    CONSTRAINT fk_inst_plan FOREIGN KEY (plan_id) REFERENCES plans(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SQL],
            'core_004_browser_sessions' => ['sqlite' => <<<'SQL'
CREATE TABLE browser_sessions (
    token_hash TEXT PRIMARY KEY,
    user_id INTEGER NOT NULL REFERENCES users(id),
    created_at INTEGER NOT NULL,
    expires_at INTEGER NOT NULL
);
CREATE INDEX ix_browser_sessions_expiry ON browser_sessions(expires_at);
SQL, 'mysql' => <<<'SQL'
CREATE TABLE browser_sessions (
    token_hash CHAR(64) PRIMARY KEY,
    user_id BIGINT NOT NULL,
    created_at BIGINT NOT NULL,
    expires_at BIGINT NOT NULL,
    KEY ix_browser_sessions_expiry (expires_at),
    CONSTRAINT fk_browser_sessions_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SQL],
            'core_005_organizations' => ['sqlite' => <<<'SQL'
ALTER TABLE contacts ADD COLUMN contact_type TEXT NOT NULL DEFAULT 'person';
CREATE TABLE organization_members (
    contact_id INTEGER NOT NULL REFERENCES contacts(id),
    user_id INTEGER NOT NULL REFERENCES users(id),
    created_at INTEGER NOT NULL,
    PRIMARY KEY (contact_id, user_id)
);
CREATE INDEX ix_org_members_user ON organization_members(user_id, contact_id);
SQL, 'mysql' => <<<'SQL'
ALTER TABLE contacts ADD COLUMN contact_type VARCHAR(16) NOT NULL DEFAULT 'person';
CREATE TABLE organization_members (
    contact_id BIGINT NOT NULL,
    user_id BIGINT NOT NULL,
    created_at BIGINT NOT NULL,
    PRIMARY KEY (contact_id, user_id),
    KEY ix_org_members_user (user_id, contact_id),
    CONSTRAINT fk_org_members_contact FOREIGN KEY (contact_id) REFERENCES contacts(id),
    CONSTRAINT fk_org_members_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SQL],
            'core_006_organization_invoice_notes' => ['sqlite' => <<<'SQL'
ALTER TABLE contacts ADD COLUMN invoice_note TEXT;
SQL, 'mysql' => <<<'SQL'
ALTER TABLE contacts ADD COLUMN invoice_note TEXT NULL;
SQL],
            'core_007_organization_invoices' => ['sqlite' => <<<'SQL'
ALTER TABLE contacts ADD COLUMN phone TEXT;
ALTER TABLE contacts ADD COLUMN address TEXT;
CREATE TABLE organization_invoices (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id),
    contact_id INTEGER NOT NULL REFERENCES contacts(id),
    invoice_no TEXT UNIQUE,
    tx_id INTEGER UNIQUE REFERENCES transactions(id),
    subtotal INTEGER NOT NULL,
    discount_total INTEGER NOT NULL,
    total INTEGER NOT NULL,
    invoice_note TEXT,
    created_at INTEGER NOT NULL
);
CREATE INDEX ix_org_invoices_contact ON organization_invoices(contact_id, id);
CREATE TABLE organization_invoice_items (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    invoice_id INTEGER NOT NULL REFERENCES organization_invoices(id) ON DELETE CASCADE,
    position INTEGER NOT NULL,
    description TEXT NOT NULL,
    quantity INTEGER NOT NULL,
    unit_price INTEGER NOT NULL,
    discount_percent INTEGER NOT NULL DEFAULT 0,
    subtotal INTEGER NOT NULL,
    discount_amount INTEGER NOT NULL,
    total INTEGER NOT NULL,
    UNIQUE (invoice_id, position)
);
SQL, 'mysql' => <<<'SQL'
ALTER TABLE contacts ADD COLUMN phone VARCHAR(50) NULL;
ALTER TABLE contacts ADD COLUMN address TEXT NULL;
CREATE TABLE organization_invoices (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    contact_id BIGINT NOT NULL,
    invoice_no VARCHAR(40) NULL UNIQUE,
    tx_id BIGINT NULL UNIQUE,
    subtotal BIGINT NOT NULL,
    discount_total BIGINT NOT NULL,
    total BIGINT NOT NULL,
    invoice_note TEXT NULL,
    created_at BIGINT NOT NULL,
    KEY ix_org_invoices_contact (contact_id, id),
    CONSTRAINT fk_org_invoice_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_org_invoice_contact FOREIGN KEY (contact_id) REFERENCES contacts(id),
    CONSTRAINT fk_org_invoice_tx FOREIGN KEY (tx_id) REFERENCES transactions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE organization_invoice_items (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    invoice_id BIGINT NOT NULL,
    position INT NOT NULL,
    description TEXT NOT NULL,
    quantity INT NOT NULL,
    unit_price BIGINT NOT NULL,
    discount_percent INT NOT NULL DEFAULT 0,
    subtotal BIGINT NOT NULL,
    discount_amount BIGINT NOT NULL,
    total BIGINT NOT NULL,
    UNIQUE KEY ux_org_invoice_item_position (invoice_id, position),
    CONSTRAINT fk_org_invoice_item_invoice FOREIGN KEY (invoice_id) REFERENCES organization_invoices(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SQL],
            'core_008_account_reminders' => ['sqlite' => <<<'SQL'
CREATE TABLE account_reminders (
    contact_id INTEGER PRIMARY KEY REFERENCES contacts(id),
    sent_by INTEGER NOT NULL REFERENCES users(id),
    sent_at INTEGER NOT NULL
);
SQL, 'mysql' => <<<'SQL'
CREATE TABLE account_reminders (
    contact_id BIGINT PRIMARY KEY,
    sent_by BIGINT NOT NULL,
    sent_at BIGINT NOT NULL,
    CONSTRAINT fk_account_reminder_contact FOREIGN KEY (contact_id) REFERENCES contacts(id),
    CONSTRAINT fk_account_reminder_user FOREIGN KEY (sent_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SQL],
            'core_009_organization_logos_and_issuers' => ['sqlite' => <<<'SQL'
ALTER TABLE contacts ADD COLUMN logo_data TEXT;
CREATE TABLE issuer_profiles (
    user_id INTEGER PRIMARY KEY REFERENCES users(id),
    company_name TEXT NOT NULL,
    phone TEXT,
    address TEXT,
    logo_data TEXT,
    updated_at INTEGER NOT NULL
);
SQL, 'mysql' => <<<'SQL'
ALTER TABLE contacts ADD COLUMN logo_data MEDIUMTEXT NULL;
CREATE TABLE issuer_profiles (
    user_id BIGINT PRIMARY KEY,
    company_name VARCHAR(100) NOT NULL,
    phone VARCHAR(50) NULL,
    address TEXT NULL,
    logo_data MEDIUMTEXT NULL,
    updated_at BIGINT NOT NULL,
    CONSTRAINT fk_issuer_profile_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SQL],
            'core_010_personal_profiles' => ['sqlite' => <<<'SQL'
ALTER TABLE users ADD COLUMN profile_name TEXT;
ALTER TABLE users ADD COLUMN profile_phone TEXT;
ALTER TABLE users ADD COLUMN profile_address TEXT;
SQL, 'mysql' => <<<'SQL'
ALTER TABLE users ADD COLUMN profile_name VARCHAR(100) NULL;
ALTER TABLE users ADD COLUMN profile_phone VARCHAR(50) NULL;
ALTER TABLE users ADD COLUMN profile_address TEXT NULL;
SQL],
            'core_011_account_scopes' => ['sqlite' => <<<'SQL'
ALTER TABLE contacts ADD COLUMN account_scope TEXT NOT NULL DEFAULT 'personal';
ALTER TABLE plans ADD COLUMN account_scope TEXT NOT NULL DEFAULT 'personal';
CREATE INDEX ix_contacts_scope ON contacts(user_id, account_scope);
CREATE INDEX ix_plans_scope ON plans(user_id, account_scope);
SQL, 'mysql' => <<<'SQL'
ALTER TABLE contacts ADD COLUMN account_scope VARCHAR(16) NOT NULL DEFAULT 'personal';
ALTER TABLE plans ADD COLUMN account_scope VARCHAR(16) NOT NULL DEFAULT 'personal';
CREATE INDEX ix_contacts_scope ON contacts(user_id, account_scope);
CREATE INDEX ix_plans_scope ON plans(user_id, account_scope);
SQL],
            'core_012_account_trustees' => ['sqlite' => <<<'SQL'
CREATE TABLE account_trustees (
    contact_id INTEGER NOT NULL REFERENCES contacts(id),
    user_id INTEGER NOT NULL REFERENCES users(id),
    created_at INTEGER NOT NULL,
    PRIMARY KEY (contact_id, user_id)
);
CREATE INDEX ix_account_trustees_user ON account_trustees(user_id, contact_id);
SQL, 'mysql' => <<<'SQL'
CREATE TABLE account_trustees (
    contact_id BIGINT NOT NULL,
    user_id BIGINT NOT NULL,
    created_at BIGINT NOT NULL,
    PRIMARY KEY (contact_id, user_id),
    KEY ix_account_trustees_user (user_id, contact_id),
    CONSTRAINT fk_account_trustees_contact FOREIGN KEY (contact_id) REFERENCES contacts(id),
    CONSTRAINT fk_account_trustees_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SQL],
        ];
    }

    /** MariaDB flavour of core_001 (same tables; BIGINT ids, VARCHAR keys, generated column for the partial unique index). */
    private static function mysqlInit(): string
    {
        return <<<'SQL'
CREATE TABLE users (
    id BIGINT PRIMARY KEY,
    first_name VARCHAR(255) NOT NULL DEFAULT '',
    last_name VARCHAR(255) NOT NULL DEFAULT '',
    username VARCHAR(64) NULL,
    started TINYINT NOT NULL DEFAULT 0,
    onboarded TINYINT NOT NULL DEFAULT 0,
    invited TINYINT NOT NULL DEFAULT 0,
    plan VARCHAR(32) NOT NULL DEFAULT 'free',
    plan_expires_at BIGINT NULL,
    created_at BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE contacts (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    name VARCHAR(100) NOT NULL,
    name_norm VARCHAR(191) NOT NULL,
    note TEXT NULL,
    linked_user_id BIGINT NULL,
    notify TINYINT NOT NULL DEFAULT 1,
    archived_at BIGINT NULL,
    created_at BIGINT NOT NULL,
    active_norm VARCHAR(191) AS (IF(archived_at IS NULL, name_norm, NULL)) STORED,
    UNIQUE KEY ux_contacts_name (user_id, active_norm),
    KEY ix_contacts_linked (linked_user_id),
    CONSTRAINT fk_contacts_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_contacts_linked FOREIGN KEY (linked_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE transactions (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    contact_id BIGINT NOT NULL,
    type VARCHAR(8) NOT NULL,
    delta BIGINT NOT NULL,
    reason TEXT NULL,
    source VARCHAR(32) NOT NULL DEFAULT 'manual',
    claim_id BIGINT NULL,
    ref_type VARCHAR(32) NULL,
    ref_id BIGINT NULL,
    created_by BIGINT NULL,
    created_at BIGINT NOT NULL,
    voided_at BIGINT NULL,
    KEY ix_tx_contact (contact_id, id),
    KEY ix_tx_user (user_id, id),
    CONSTRAINT chk_tx_type CHECK (type IN ('add','sub')),
    CONSTRAINT fk_tx_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_tx_contact FOREIGN KEY (contact_id) REFERENCES contacts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE claims (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    claimant_id BIGINT NOT NULL,
    owner_id BIGINT NOT NULL,
    contact_id BIGINT NOT NULL,
    type VARCHAR(8) NOT NULL DEFAULT 'sub',
    amount BIGINT NOT NULL,
    reason TEXT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'pending',
    tx_id BIGINT NULL,
    created_at BIGINT NOT NULL,
    resolved_at BIGINT NULL,
    KEY ix_claims_owner (owner_id, status),
    CONSTRAINT fk_claims_claimant FOREIGN KEY (claimant_id) REFERENCES users(id),
    CONSTRAINT fk_claims_owner FOREIGN KEY (owner_id) REFERENCES users(id),
    CONSTRAINT fk_claims_contact FOREIGN KEY (contact_id) REFERENCES contacts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE invites (
    token VARCHAR(64) PRIMARY KEY,
    owner_id BIGINT NOT NULL,
    contact_id BIGINT NOT NULL,
    created_at BIGINT NOT NULL,
    expires_at BIGINT NOT NULL,
    used_by BIGINT NULL,
    used_at BIGINT NULL,
    CONSTRAINT fk_inv_owner FOREIGN KEY (owner_id) REFERENCES users(id),
    CONSTRAINT fk_inv_contact FOREIGN KEY (contact_id) REFERENCES contacts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE bindings (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT NOT NULL,
    chat_id BIGINT NOT NULL,
    thread_id BIGINT NOT NULL DEFAULT 0,
    title VARCHAR(255) NULL,
    created_at BIGINT NOT NULL,
    UNIQUE KEY ux_bind (user_id, chat_id, thread_id),
    CONSTRAINT fk_bind_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE states (
    user_id BIGINT NOT NULL,
    chat_id BIGINT NOT NULL,
    name VARCHAR(64) NOT NULL,
    data MEDIUMTEXT NOT NULL,
    expires_at BIGINT NOT NULL,
    PRIMARY KEY (user_id, chat_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE seen_updates (update_id BIGINT PRIMARY KEY) ENGINE=InnoDB;
CREATE TABLE kv (k VARCHAR(128) PRIMARY KEY, v TEXT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SQL;
    }
}
