<?php
// Run from the project root: php sql/migrate_member_optional_fields.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/db.php';
$pdo = getDB(true);
// Existing member values are preserved; defaults allow creation to omit unused fields.
$pdo->exec("ALTER TABLE tin_members
    ALTER COLUMN email SET DEFAULT '',
    ALTER COLUMN current_do_position SET DEFAULT '',
    ALTER COLUMN skill_ids SET DEFAULT '',
    ALTER COLUMN profile_link SET DEFAULT '',
    ALTER COLUMN updated_by SET DEFAULT 0,
    MODIFY gender ENUM('M','F') NULL DEFAULT NULL");
echo "Member creation defaults are ready. Club assignments use tin_members_club_role.\n";
