<?php
require_once __DIR__ . '/includes/security.php';
requirePostAndCsrf();
header('Content-Type: application/json; charset=UTF-8');
// Keep accidental SQL/debug output from corrupting the JSON response.
ob_start();
$stage = 'validation';
try {
    require_once __DIR__ . '/config/db.php';
    ini_set('display_errors', '0');
    $values = [];
    foreach (['mobile_number'=>20, 'full_name'=>500, 'club_id'=>10, 'gender'=>1, 'intro'=>1500] as $field=>$limit) {
        $value = $_POST[$field] ?? '';
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value)>$limit || str_contains($value, "\0")) throw new InvalidArgumentException('Invalid ' . $field . '.');
        $values[$field] = trim($value);
    }
    if (!preg_match('/^(?:(?:\+977|977)?9[5-8]\d{8}|(?:\+91|91)?[6-9]\d{9}|(?:\+880|880|0)?1[3-9]\d{8})$/D', $values['mobile_number'])) throw new InvalidArgumentException('Enter proper mobile number (e.g: +9779851122778).');
    if ($values['full_name']==='') throw new InvalidArgumentException('Enter the full name.');
    if ($values['gender'] !== '' && !in_array($values['gender'], ['M', 'F'], true)) throw new InvalidArgumentException('Select a valid gender.');
    $stage = 'database_connection';
    $pdo = getDB(true);
    if ($values['club_id'] !== '') {
        $stage = 'club_lookup';
        $club = $pdo->prepare('SELECT club_id FROM tin_clubs WHERE club_id = ?');
        $club->execute([$values['club_id']]);
        if (!$club->fetchColumn()) throw new InvalidArgumentException('Select a valid club.');
    }
    $stage = 'creation_lock';
    if (!$pdo->query("SELECT GET_LOCK('agenda_member_creation', 5)")->fetchColumn()) throw new RuntimeException('Please retry.');
    try {
        $stage = 'begin_transaction';
        $pdo->beginTransaction();
        $stage = 'duplicate_check_prepare';
        $stmt=$pdo->prepare('SELECT id FROM tin_members WHERE mobile_number=? OR TRIM(full_name)=? LIMIT 1');
        $stage = 'duplicate_check_execute';
        $stmt->execute([$values['mobile_number'],$values['full_name']]);
        if ($stmt->fetchColumn()) throw new InvalidArgumentException('A member with this mobile number or name already exists. Select their club to find them in the suggestions.');
        // Column names come only from the validated allowlist above. Omit blank optional values.
        $insertValues = array_filter($values, static fn($value) => $value !== '');
        $columns = implode(',', array_keys($insertValues));
        $placeholders = implode(',', array_fill(0, count($insertValues), '?'));
        $stage = 'member_insert';
        $stmt=$pdo->prepare("INSERT INTO tin_members ($columns) VALUES ($placeholders)");
        $stmt->execute(array_values($insertValues));
        $memberId = $pdo->lastInsertId();
        $stage = 'member_id_update';
        $pdo->prepare('UPDATE tin_members SET member_id = ? WHERE id = ?')->execute([$memberId, $memberId]);
        $stage = 'member_catalogue';
        $member = getRoleMembers()[$memberId];
        $responseJson = json_encode(['member'=>$member], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $stage = 'commit';
        $pdo->commit();
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $pdo->query("SELECT RELEASE_LOCK('agenda_member_creation')");
    }
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    $responseJson = json_encode(['error'=>$e->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    error_log('create_member stage=' . $stage . ' ' . (string)$e);
    http_response_code(500);
    $responseJson = json_encode(['error'=>'Could not add the member. Please try again.']);
}
if (ob_get_clean() !== '') error_log('create_member: discarded unexpected output before JSON response.');
echo $responseJson;
