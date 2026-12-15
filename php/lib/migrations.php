<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/security.php';

const INVENTORY_BASE_SCHEMA_VERSION = '202609270001_secure_self_hosted_base';
const INVENTORY_RELEASE_HARDENING_VERSION = '202609270002_release_hardening';
const INVENTORY_SCHEMA_VERSION = '202609270003_initial_admin_setup_state';
const INVENTORY_ACCOUNT_INTEGRITY_VERSION = '202609280001_account_integrity';
const INVENTORY_RETURNS_VERSION = '202612150001_inventory_returns';
const INVENTORY_RECEIPT_VERSION = '202612150002_sale_receipt_basis';

function run_migrations(PDO $pdo): void
{
    $usersTableExisted = database_table_exists($pdo, 'users');
    $pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
        version VARCHAR(100) PRIMARY KEY,
        applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $baseMigrationExisted = migration_was_applied($pdo, INVENTORY_BASE_SCHEMA_VERSION);
    $initialSetupMigrationExisted = migration_was_applied($pdo, INVENTORY_SCHEMA_VERSION);
    if (!$initialSetupMigrationExisted) {
        create_application_tables($pdo);
        $isBrandNewInstallation = !$usersTableExisted && !$baseMigrationExisted;
        seed_initial_admin_setup_state($pdo, $isBrandNewInstallation);
    }

    if (!$baseMigrationExisted) {
        create_core_tables($pdo);
        migrate_users_table($pdo);
        migrate_inventory_table($pdo);
        create_application_tables($pdo);
        ensure_inventory_indexes($pdo);
        seed_registration_mode($pdo);
        report_orphaned_inventory($pdo);
        record_migration($pdo, INVENTORY_BASE_SCHEMA_VERSION);
    }

    if (!migration_was_applied($pdo, INVENTORY_RELEASE_HARDENING_VERSION)) {
        apply_release_hardening_migration($pdo);
        record_migration($pdo, INVENTORY_RELEASE_HARDENING_VERSION);
    }

    if (!$initialSetupMigrationExisted) {
        record_migration($pdo, INVENTORY_SCHEMA_VERSION);
    }

    if (!migration_was_applied($pdo, INVENTORY_ACCOUNT_INTEGRITY_VERSION)) {
        migrate_account_integrity($pdo);
        record_migration($pdo, INVENTORY_ACCOUNT_INTEGRITY_VERSION);
    }
    if (!migration_was_applied($pdo, INVENTORY_RETURNS_VERSION)) {
        add_missing_columns($pdo, 'inventory_items', ['part_origin_id' => 'INT NULL']);
        $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_sale_adjustments (
            audit_id BIGINT UNSIGNED NOT NULL,
            entry_kind ENUM('original','movement') NOT NULL,
            user_id INT NOT NULL,
            status ENUM('SOLD','PARTS_SOLD') NOT NULL,
            status_date DATE NULL,
            service_no VARCHAR(100) NOT NULL,
            batch_no VARCHAR(100) NULL,
            config_desc VARCHAR(255) NULL,
            receiver VARCHAR(100) NULL,
            remarks VARCHAR(255) NULL,
            quantity INT NOT NULL,
            profit DECIMAL(14,2) NOT NULL,
            expense DECIMAL(12,2) NOT NULL DEFAULT 0,
            PRIMARY KEY (audit_id,entry_kind),
            INDEX idx_adjustment_period (user_id,status,status_date),
            FOREIGN KEY (audit_id) REFERENCES audit_events(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        record_migration($pdo, INVENTORY_RETURNS_VERSION);
    }
    if (!migration_was_applied($pdo, INVENTORY_RECEIPT_VERSION)) {
        add_missing_columns($pdo, 'inventory_items', [
            'sale_basis_qty'=>'INT NULL', 'sale_basis_amount'=>'DECIMAL(12,2) NULL',
        ]);
        record_migration($pdo, INVENTORY_RECEIPT_VERSION);
    }
}

function database_table_exists(PDO $pdo, string $table): bool
{
    $statement = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $statement->execute([$table]);
    return (int) $statement->fetchColumn() > 0;
}

function migration_was_applied(PDO $pdo, string $version): bool
{
    $check = $pdo->prepare('SELECT COUNT(*) FROM schema_migrations WHERE version = ?');
    $check->execute([$version]);
    return (int) $check->fetchColumn() > 0;
}

function record_migration(PDO $pdo, string $version): void
{
    $record = $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)');
    $record->execute([$version]);
}

function create_core_tables(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(50) NOT NULL UNIQUE,
        password VARCHAR(255) NOT NULL,
        role ENUM('admin', 'user') NOT NULL DEFAULT 'user',
        parent_id INT NOT NULL DEFAULT 0,
        perm_finance TINYINT(1) NOT NULL DEFAULT 1,
        perm_edit TINYINT(1) NOT NULL DEFAULT 1,
        perm_delete TINYINT(1) NOT NULL DEFAULT 1,
        perm_download_tpl TINYINT(1) NOT NULL DEFAULT 1,
        perm_import TINYINT(1) NOT NULL DEFAULT 1,
        perm_add TINYINT(1) NOT NULL DEFAULT 1,
        perm_export TINYINT(1) NOT NULL DEFAULT 1,
        perm_history_view INT NOT NULL DEFAULT 999,
        perm_tab_us TINYINT(1) NOT NULL DEFAULT 1,
        perm_tab_transit TINYINT(1) NOT NULL DEFAULT 1,
        perm_tab_cn TINYINT(1) NOT NULL DEFAULT 1,
        perm_tab_sold TINYINT(1) NOT NULL DEFAULT 1,
        perm_tab_parts TINYINT(1) NOT NULL DEFAULT 1,
        perm_tab_parts_sold TINYINT(1) NOT NULL DEFAULT 1,
        perm_tab_repair TINYINT(1) NOT NULL DEFAULT 1,
        perm_tab_repair_done TINYINT(1) NOT NULL DEFAULT 1,
        lock_tab_us TINYINT(1) NOT NULL DEFAULT 0,
        lock_tab_transit TINYINT(1) NOT NULL DEFAULT 0,
        lock_tab_cn TINYINT(1) NOT NULL DEFAULT 0,
        lock_tab_sold TINYINT(1) NOT NULL DEFAULT 1,
        lock_tab_parts TINYINT(1) NOT NULL DEFAULT 0,
        lock_tab_parts_sold TINYINT(1) NOT NULL DEFAULT 1,
        lock_tab_repair TINYINT(1) NOT NULL DEFAULT 0,
        lock_tab_repair_done TINYINT(1) NOT NULL DEFAULT 0,
        timeout_minutes INT NOT NULL DEFAULT 20,
        lock_password VARCHAR(255) NULL,
        sec_q1 VARCHAR(255) NULL,
        sec_a1 VARCHAR(255) NULL,
        sec_q2 VARCHAR(255) NULL,
        sec_a2 VARCHAR(255) NULL,
        sec_q3 VARCHAR(255) NULL,
        sec_a3 VARCHAR(255) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_items (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL DEFAULT 0,
        service_no VARCHAR(100) NOT NULL,
        batch_no VARCHAR(100) NULL,
        quantity INT NOT NULL DEFAULT 1,
        status ENUM('US', 'TRANSIT', 'CN_WH', 'SOLD', 'REPAIR', 'REPAIR_DONE', 'PARTS', 'PARTS_SOLD') NOT NULL DEFAULT 'US',
        status_date DATE NULL,
        status_timestamp DATETIME NULL,
        config_desc VARCHAR(255) NULL,
        cost_rmb DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        freight DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        receiver VARCHAR(100) NULL,
        remarks VARCHAR(255) NULL,
        collected_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_user_status_date (user_id, status, status_date),
        INDEX idx_service_no (service_no)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS login_blocks (
        id INT AUTO_INCREMENT PRIMARY KEY,
        type ENUM('ip', 'username') NOT NULL,
        identifier VARCHAR(100) NOT NULL,
        failed_count INT NOT NULL DEFAULT 0,
        lock_until DATETIME NULL,
        UNIQUE KEY uq_login_block (type, identifier)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function migrate_users_table(PDO $pdo): void
{
    $columns = [
        'perm_finance' => "TINYINT(1) NOT NULL DEFAULT 1",
        'perm_edit' => "TINYINT(1) NOT NULL DEFAULT 1",
        'perm_delete' => "TINYINT(1) NOT NULL DEFAULT 1",
        'perm_download_tpl' => "TINYINT(1) NOT NULL DEFAULT 1",
        'perm_import' => "TINYINT(1) NOT NULL DEFAULT 1",
        'perm_add' => "TINYINT(1) NOT NULL DEFAULT 1",
        'perm_export' => "TINYINT(1) NOT NULL DEFAULT 1",
        'perm_history_view' => "INT NOT NULL DEFAULT 999",
        'perm_tab_us' => "TINYINT(1) NOT NULL DEFAULT 1",
        'perm_tab_transit' => "TINYINT(1) NOT NULL DEFAULT 1",
        'perm_tab_cn' => "TINYINT(1) NOT NULL DEFAULT 1",
        'perm_tab_sold' => "TINYINT(1) NOT NULL DEFAULT 1",
        'perm_tab_parts' => "TINYINT(1) NOT NULL DEFAULT 1",
        'perm_tab_parts_sold' => "TINYINT(1) NOT NULL DEFAULT 1",
        'perm_tab_repair' => "TINYINT(1) NOT NULL DEFAULT 1",
        'perm_tab_repair_done' => "TINYINT(1) NOT NULL DEFAULT 1",
        'lock_tab_us' => "TINYINT(1) NOT NULL DEFAULT 0",
        'lock_tab_transit' => "TINYINT(1) NOT NULL DEFAULT 0",
        'lock_tab_cn' => "TINYINT(1) NOT NULL DEFAULT 0",
        'lock_tab_sold' => "TINYINT(1) NOT NULL DEFAULT 1",
        'lock_tab_parts' => "TINYINT(1) NOT NULL DEFAULT 0",
        'lock_tab_parts_sold' => "TINYINT(1) NOT NULL DEFAULT 1",
        'lock_tab_repair' => "TINYINT(1) NOT NULL DEFAULT 0",
        'lock_tab_repair_done' => "TINYINT(1) NOT NULL DEFAULT 0",
        'timeout_minutes' => "INT NOT NULL DEFAULT 20",
        'lock_password' => "VARCHAR(255) NULL",
        'sec_q1' => "VARCHAR(255) NULL",
        'sec_a1' => "VARCHAR(255) NULL",
        'sec_q2' => "VARCHAR(255) NULL",
        'sec_a2' => "VARCHAR(255) NULL",
        'sec_q3' => "VARCHAR(255) NULL",
        'sec_a3' => "VARCHAR(255) NULL",
    ];
    add_missing_columns($pdo, 'users', $columns);
}

function migrate_inventory_table(PDO $pdo): void
{
    $columns = [
        'user_id' => "INT NOT NULL DEFAULT 0",
        'batch_no' => "VARCHAR(50) NULL",
        'quantity' => "INT NOT NULL DEFAULT 1",
        'status_date' => "DATE NULL",
        'status_timestamp' => "DATETIME NULL",
        'cost_rmb' => "DECIMAL(12,2) NOT NULL DEFAULT 0.00",
        'remarks' => "VARCHAR(255) NULL",
        'updated_at' => "TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP",
    ];
    add_missing_columns($pdo, 'inventory_items', $columns);

    $pdo->exec("ALTER TABLE inventory_items MODIFY COLUMN status ENUM('US', 'TRANSIT', 'CN_WH', 'SOLD', 'REPAIR', 'REPAIR_DONE', 'PARTS', 'PARTS_SOLD') NOT NULL DEFAULT 'US'");
}

function create_application_tables(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS app_settings (
        setting_key VARCHAR(100) PRIMARY KEY,
        setting_value TEXT NOT NULL,
        updated_by INT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS registration_invites (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        code_hash CHAR(64) NOT NULL UNIQUE,
        created_by INT NOT NULL,
        expires_at DATETIME NULL,
        used_at DATETIME NULL,
        used_by INT NULL,
        revoked_at DATETIME NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_invites_available (used_at, revoked_at, expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function add_missing_columns(PDO $pdo, string $table, array $columns): void
{
    $existing = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $existing->execute([$table]);
    $present = array_fill_keys($existing->fetchAll(PDO::FETCH_COLUMN), true);

    foreach ($columns as $name => $definition) {
        if (!isset($present[$name])) {
            $pdo->exec(sprintf('ALTER TABLE `%s` ADD COLUMN `%s` %s', $table, $name, $definition));
        }
    }
}

function ensure_inventory_indexes(PDO $pdo): void
{
    $indexes = $pdo->query('SHOW INDEX FROM inventory_items')->fetchAll();
    $byName = [];
    foreach ($indexes as $index) {
        $byName[$index['Key_name']][] = $index;
    }

    foreach ($byName as $name => $parts) {
        usort($parts, static fn (array $a, array $b): int => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index']);
        $columns = array_column($parts, 'Column_name');
        $isUnique = (int) $parts[0]['Non_unique'] === 0;
        if ($name !== 'PRIMARY' && $isUnique && $columns === ['service_no']) {
            $pdo->exec(sprintf('ALTER TABLE inventory_items DROP INDEX `%s`', str_replace('`', '``', $name)));
            unset($byName[$name]);
        }
    }

    if (!isset($byName['idx_user_status_date'])) {
        $pdo->exec('CREATE INDEX idx_user_status_date ON inventory_items (user_id, status, status_date)');
    }
    if (!isset($byName['idx_service_no'])) {
        $pdo->exec('CREATE INDEX idx_service_no ON inventory_items (service_no)');
    }
}

function seed_registration_mode(PDO $pdo): void
{
    $mode = strtolower((string) app_config('DEFAULT_REGISTRATION_MODE', 'invite'));
    if (!in_array($mode, ['closed', 'invite', 'open'], true)) {
        throw new RuntimeException('DEFAULT_REGISTRATION_MODE must be closed, invite, or open');
    }
    $statement = $pdo->prepare('INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES (?, ?)');
    $statement->execute(['registration_mode', $mode]);
}

function seed_initial_admin_setup_state(PDO $pdo, bool $isBrandNewInstallation): void
{
    $state = $isBrandNewInstallation ? 'pending' : 'complete';
    $statement = $pdo->prepare('INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES (?, ?)');
    $statement->execute(['initial_admin_setup', $state]);
}

function report_orphaned_inventory(PDO $pdo): void
{
    $count = (int) $pdo->query('SELECT COUNT(*) FROM inventory_items i LEFT JOIN users u ON u.id = i.user_id WHERE i.user_id <> 0 AND u.id IS NULL')->fetchColumn();
    if ($count > 0) {
        error_log("Inventory migration retained {$count} orphaned inventory row(s) for manual review");
    }
}

function apply_release_hardening_migration(PDO $pdo): void
{
    $columns = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $columns->execute(['inventory_items']);
    $present = array_fill_keys($columns->fetchAll(PDO::FETCH_COLUMN), true);

    $pdo->exec('ALTER TABLE inventory_items MODIFY COLUMN service_no VARCHAR(100) NOT NULL');
    $pdo->exec('ALTER TABLE inventory_items MODIFY COLUMN batch_no VARCHAR(100) NULL');

    if (isset($present['cost_us'], $present['cost_rmb'])) {
        $pdo->exec('UPDATE inventory_items SET cost_rmb = cost_us WHERE (cost_rmb IS NULL OR cost_rmb = 0) AND cost_us IS NOT NULL AND cost_us <> 0');
    }
}

function validate_account_integrity_ownership(PDO $pdo): void
{
    $invalid = [
        'employees with a missing primary account' => (int) $pdo->query("SELECT COUNT(*)
            FROM users employee
            LEFT JOIN users owner ON owner.id = employee.parent_id
            WHERE employee.parent_id <> 0 AND owner.id IS NULL")->fetchColumn(),
        'employees whose parent is not a primary account' => (int) $pdo->query("SELECT COUNT(*)
            FROM users employee
            JOIN users owner ON owner.id = employee.parent_id
            WHERE employee.parent_id <> 0 AND owner.parent_id <> 0")->fetchColumn(),
        'inventory rows with a missing owner' => (int) $pdo->query("SELECT COUNT(*)
            FROM inventory_items item
            LEFT JOIN users owner ON owner.id = item.user_id
            WHERE owner.id IS NULL")->fetchColumn(),
        'inventory rows owned by an employee' => (int) $pdo->query("SELECT COUNT(*)
            FROM inventory_items item
            JOIN users owner ON owner.id = item.user_id
            WHERE owner.parent_id <> 0")->fetchColumn(),
    ];

    $problems = [];
    foreach ($invalid as $label => $count) {
        if ($count > 0) {
            $problems[] = "{$label}: {$count}";
        }
    }
    if ($problems !== []) {
        throw new RuntimeException('Account integrity migration stopped; repair ownership before retrying: ' . implode('; ', $problems));
    }
}

function database_index_exists(PDO $pdo, string $table, string $index): bool
{
    $statement = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
    $statement->execute([$table, $index]);
    return (int) $statement->fetchColumn() > 0;
}

function database_constraint_exists(PDO $pdo, string $constraint): bool
{
    $statement = $pdo->prepare('SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = ?');
    $statement->execute([$constraint]);
    return (int) $statement->fetchColumn() > 0;
}

function create_account_integrity_tables(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS tenant_inventory_state (
        tenant_id INT NOT NULL PRIMARY KEY,
        revision BIGINT UNSIGNED NOT NULL DEFAULT 0,
        updated_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS audit_events (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        tenant_id INT NOT NULL,
        actor_user_id INT NULL,
        actor_username VARCHAR(50) NOT NULL,
        action_type VARCHAR(64) NOT NULL,
        entity_type VARCHAR(32) NOT NULL,
        entity_id BIGINT NULL,
        service_no VARCHAR(100) NULL,
        before_json JSON NULL,
        after_json JSON NULL,
        source_event_id BIGINT UNSIGNED NULL,
        created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        UNIQUE KEY uq_audit_restore_source (source_event_id),
        INDEX idx_audit_tenant_id (tenant_id, id),
        INDEX idx_audit_tenant_created (tenant_id, created_at, id),
        INDEX idx_audit_tenant_entity (tenant_id, entity_type, entity_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function ensure_account_integrity_constraints(PDO $pdo): void
{
    if (!database_index_exists($pdo, 'users', 'idx_users_parent_id')) {
        $pdo->exec('CREATE INDEX idx_users_parent_id ON users (parent_id)');
    }
    if (!database_index_exists($pdo, 'audit_events', 'idx_audit_tenant_id')) {
        $pdo->exec('CREATE INDEX idx_audit_tenant_id ON audit_events (tenant_id, id)');
    }

    if (!database_constraint_exists($pdo, 'fk_inventory_owner')) {
        $pdo->exec('ALTER TABLE inventory_items ADD CONSTRAINT fk_inventory_owner
            FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
    }
    if (!database_constraint_exists($pdo, 'fk_tenant_state_owner')) {
        $pdo->exec('ALTER TABLE tenant_inventory_state ADD CONSTRAINT fk_tenant_state_owner
            FOREIGN KEY (tenant_id) REFERENCES users (id) ON DELETE CASCADE');
    }
    if (!database_constraint_exists($pdo, 'fk_audit_tenant')) {
        $pdo->exec('ALTER TABLE audit_events ADD CONSTRAINT fk_audit_tenant
            FOREIGN KEY (tenant_id) REFERENCES users (id) ON DELETE CASCADE');
    }
}

function create_account_integrity_triggers(PDO $pdo): void
{
    $triggers = [
        'trg_users_parent_insert' => "CREATE TRIGGER trg_users_parent_insert BEFORE INSERT ON users FOR EACH ROW
            BEGIN
                IF NEW.parent_id <> 0 AND (SELECT COUNT(*) FROM users owner WHERE owner.id = NEW.parent_id AND owner.parent_id = 0) <> 1 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'employee parent must be an existing primary account';
                END IF;
            END",
        'trg_users_parent_update' => "CREATE TRIGGER trg_users_parent_update BEFORE UPDATE ON users FOR EACH ROW
            BEGIN
                IF OLD.parent_id = 0 AND NEW.parent_id <> 0 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'primary account ownership cannot be changed';
                END IF;
                IF NEW.parent_id <> 0 AND (SELECT COUNT(*) FROM users owner WHERE owner.id = NEW.parent_id AND owner.parent_id = 0) <> 1 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'employee parent must be an existing primary account';
                END IF;
            END",
        'trg_users_primary_delete' => "CREATE TRIGGER trg_users_primary_delete BEFORE DELETE ON users FOR EACH ROW
            BEGIN
                IF OLD.parent_id = 0 AND EXISTS (SELECT 1 FROM users employee WHERE employee.parent_id = OLD.id) THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'delete employee accounts before deleting their primary account';
                END IF;
            END",
        'trg_inventory_owner_insert' => "CREATE TRIGGER trg_inventory_owner_insert BEFORE INSERT ON inventory_items FOR EACH ROW
            BEGIN
                IF (SELECT COUNT(*) FROM users owner WHERE owner.id = NEW.user_id AND owner.parent_id = 0) <> 1 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'inventory owner must be an existing primary account';
                END IF;
            END",
        'trg_inventory_owner_update' => "CREATE TRIGGER trg_inventory_owner_update BEFORE UPDATE ON inventory_items FOR EACH ROW
            BEGIN
                IF (SELECT COUNT(*) FROM users owner WHERE owner.id = NEW.user_id AND owner.parent_id = 0) <> 1 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'inventory owner must be an existing primary account';
                END IF;
            END",
    ];

    foreach ($triggers as $name => $sql) {
        $pdo->exec('DROP TRIGGER IF EXISTS `' . $name . '`');
        $pdo->exec($sql);
    }
}

function migrate_account_integrity(PDO $pdo): void
{
    validate_account_integrity_ownership($pdo);
    add_missing_columns($pdo, 'users', [
        'session_version' => 'BIGINT UNSIGNED NOT NULL DEFAULT 1',
    ]);
    add_missing_columns($pdo, 'inventory_items', [
        'row_version' => 'BIGINT UNSIGNED NOT NULL DEFAULT 1',
    ]);
    create_account_integrity_tables($pdo);
    $pdo->exec("INSERT IGNORE INTO tenant_inventory_state (tenant_id, revision)
        SELECT id, 0 FROM users WHERE parent_id = 0");
    ensure_account_integrity_constraints($pdo);
    create_account_integrity_triggers($pdo);
}

function bootstrap_admin(PDO $pdo, string $username, string $password): bool
{
    $username = trim($username);
    if ($username === '' || strlen($username) < 3 || strlen($username) > 50) {
        throw new RuntimeException('Administrator username must contain 3 to 50 characters');
    }
    $passwordResult = validate_password($password);
    if (!$passwordResult['valid']) {
        throw new RuntimeException(implode(' ', $passwordResult['errors']));
    }

    $pdo->beginTransaction();
    try {
        $state = $pdo->query("SELECT setting_value FROM app_settings WHERE setting_key = 'initial_admin_setup' FOR UPDATE")->fetchColumn();
        if ($state === false) {
            throw new RuntimeException('Initial administrator setup state is missing');
        }
        if ($state !== 'pending') {
            $pdo->rollBack();
            return false;
        }
        $count = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        if ($count > 0) {
            $pdo->prepare("UPDATE app_settings SET setting_value = 'complete' WHERE setting_key = 'initial_admin_setup'")->execute();
            $pdo->commit();
            return false;
        }
        $statement = $pdo->prepare("INSERT INTO users (username, password, role, parent_id) VALUES (?, ?, 'admin', 0)");
        $statement->execute([$username, password_hash($password, PASSWORD_DEFAULT)]);
        $pdo->prepare("UPDATE app_settings SET setting_value = 'complete' WHERE setting_key = 'initial_admin_setup'")->execute();
        $pdo->commit();
        return true;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}
