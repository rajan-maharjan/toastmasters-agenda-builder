<?php
// Integration check against a migrated development database. Test records are removed afterwards.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../config/db.php';
function checkMember(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function memberRequest(array $input): array {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SESSION['csrf_token'] = 'member-test-token';
    $_POST = $input + ['csrf_token' => $_SESSION['csrf_token']];
    http_response_code(200);
    ob_start();
    try {
        require __DIR__ . '/../create_member.php';
        $body = ob_get_contents();
    } finally { ob_end_clean(); }
    return [http_response_code(), json_decode($body, true, 512, JSON_THROW_ON_ERROR)];
}
$pdo = getDB(true);
$token = bin2hex(random_bytes(8));
$input = ['mobile_number' => '+97798' . random_int(10000000, 99999999), 'full_name' => 'Member regression ' . $token, 'intro' => 'Introduction ' . $token];
$club = $pdo->query('SELECT club_id, club_name FROM tin_clubs ORDER BY club_id LIMIT 1')->fetch();
checkMember((bool)$club, 'This integration check requires a development club.');
$input['club_id'] = (string)$club['club_id'];
$createdId = null;
try {
    [$status, $data] = memberRequest($input);
    checkMember($status === 200 && isset($data['member']['member_id']), 'Creation without gender failed: ' . json_encode($data));
    $createdId = (string)$data['member']['member_id'];
    $stmt = $pdo->prepare('SELECT id, member_id, gender, intro FROM tin_members WHERE id = ?');
    $stmt->execute([$createdId]);
    $row = $stmt->fetch();
    checkMember($row && (string)$row['id'] === $createdId && (string)$row['member_id'] === $createdId && $row['gender'] === null, 'Member ID must equal the generated ID and optional gender must remain unset.');
    checkMember(isset(getRoleMembers()[$createdId]), 'New member is missing from agenda suggestions.');
    $link = $pdo->prepare("SELECT fy_id,is_primary,role_code FROM tin_members_club_role WHERE member_id = ? AND club_id = ?");
    $link->execute([$createdId, $club['club_id']]);
    $membership = $link->fetch();
    checkMember($membership && (int)$membership['fy_id'] === 5 && $membership['is_primary'] === 'Y' && $membership['role_code'] === 'MEM', 'Member club association was not created correctly.');
    [$status] = memberRequest($input);
    checkMember($status === 422, 'Duplicate member should be rejected.');
    [$status] = memberRequest(array_replace($input, ['mobile_number' => 'invalid']));
    checkMember($status === 422, 'Invalid mobile should be rejected.');

    $meetingId = $pdo->query('SELECT id FROM tiab_meetings ORDER BY id LIMIT 1')->fetchColumn();
    checkMember($meetingId !== false, 'This integration check requires an existing development agenda.');
    $pdo->beginTransaction();
    $catalogueMember = getRoleMembers()[$createdId];
    checkMember(in_array((string)$club['club_id'], $catalogueMember['club_ids'], true), 'Member club is missing from autocomplete.');
    checkMember(str_contains($catalogueMember['label'], '(' . $club['club_name'] . ')'), 'Autocomplete label is missing the club name.');
    $pdo->prepare('INSERT INTO tiab_functional_roles (meeting_id, role_key, member_id) VALUES (?, ?, ?)')->execute([$meetingId, 'member_regression_test', $createdId]);
    $meeting = getMeetingFull((int)$meetingId);
    checkMember((string)$meeting['role_member_ids']['member_regression_test'] === $createdId, 'Agenda lost the generated member ID.');
    checkMember($meeting['roles']['member_regression_test'] === $input['full_name'], 'Agenda did not resolve the member name by primary ID.');
    checkMember($meeting['role_intros']['member_regression_test'] === $input['intro'], 'Agenda did not resolve the introduction by primary ID.');
    $pdo->rollBack();
    echo "PASS: creation without gender, generated ID, duplicate/invalid input, catalogue, agenda name and intro roundtrip.\n";
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($createdId !== null) {
        $pdo->prepare("DELETE FROM tin_members_club_role WHERE member_id = ? AND club_id = ? AND fy_id = 5 AND role_code = 'MEM'")->execute([$createdId, $club['club_id']]);
        $pdo->prepare('DELETE FROM tin_members WHERE id = ? AND full_name = ?')->execute([$createdId, $input['full_name']]);
    }
}
