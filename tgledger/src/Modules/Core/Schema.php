<?php
declare(strict_types=1);

namespace App\Modules\Core;

/** SQL for the Core module. Add new migrations as new keys; never edit applied ones. */
final class Schema
{
    /** @return array<string,string> */
    public static function migrations(): array
    {
        return ['core_001_init' => <<<'SQL'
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
SQL];
    }
}
