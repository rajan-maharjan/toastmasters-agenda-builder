<?php
// Exercise the endpoint with isolated database doubles; no real records are written.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
class MemberJsonStatement extends PDOStatement {
    public function __construct(private mixed $result = false, private string $query = '') {}
    public function fetchColumn(int $column = 0): mixed { return $this->result; }
    public function execute(?array $params = null): bool {
        if (str_starts_with($this->query, 'INSERT INTO tin_members_club_role')) {
            if ($params !== ['42', '7']) throw new RuntimeException('Incorrect club/member linkage.');
            if ($GLOBALS['failMembership']) throw new PDOException('Simulated membership insert failure');
        }
        return true;
    }
}
class MemberJsonDatabase extends PDO {
    private bool $transaction = false;
    public function __construct() {}
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false { return new MemberJsonStatement(1); }
    public function prepare(string $query, array $options = []): PDOStatement|false {
        $GLOBALS['memberQueries'][] = $query;
        return new MemberJsonStatement(str_starts_with($query, 'SELECT club_id') ? '7' : false, $query);
    }
    public function beginTransaction(): bool { $this->transaction = true; return true; }
    public function inTransaction(): bool { return $this->transaction; }
    public function commit(): bool { $GLOBALS['committed'] = true; $this->transaction = false; return true; }
    public function rollBack(): bool { $GLOBALS['rolledBack'] = true; $this->transaction = false; return true; }
    public function lastInsertId(?string $name = null): string|false { return '42'; }
}
function requirePostAndCsrf(): void {}
function getDB(bool $throwOnFailure = false): PDO {
    if (!$throwOnFailure) throw new RuntimeException('Endpoint must request exceptions for database failures.');
    if ($GLOBALS['failConnection']) throw new PDOException('Simulated unavailable database');
    return new MemberJsonDatabase();
}
function getRoleMembers(): array {
    echo 'INSERT INTO tin_members ...'; // Reproduce the reported corrupting output.
    return [42 => ['member_id' => 42, 'full_name' => 'JSON Test', 'label' => 'JSON Test (No club)', 'club_ids' => []]];
}
$source = file_get_contents(__DIR__ . '/../create_member.php');
// Replace only dependency loading so the actual endpoint runs against the doubles above.
$source = preg_replace('/^\s*require_once[^;]+;/m', '', substr($source, 5));
foreach ([[false, false, ''], [true, false, ''], [false, false, '7'], [false, true, '7']] as [$failConnection, $failMembership, $clubId]) {
    $committed = $rolledBack = false;
    $memberQueries = [];
    $_POST = ['mobile_number' => '+9779851122778', 'full_name' => 'JSON Test', 'intro' => '', 'club_id' => $clubId];
    http_response_code(200);
    ob_start();
    try { eval($source); $body = ob_get_contents(); }
    finally { ob_end_clean(); }
    $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    if ($failConnection || $failMembership) {
        if (http_response_code() !== 500 || !isset($data['error'])) throw new RuntimeException('Database failure did not return a JSON error.');
    } elseif (http_response_code() !== 200 || ($data['member']['member_id'] ?? null) !== 42) {
        throw new RuntimeException('Debug output corrupted the successful creation response.');
    }
    if ($failMembership && (!$rolledBack || $committed)) throw new RuntimeException('Membership failure must roll back the member insert.');
    if (!$failConnection && $clubId !== '' && !in_array("INSERT INTO tin_members_club_role (member_id,club_id,fy_id,is_primary,role_code) VALUES (?,?,5,'Y','MEM')", $memberQueries, true)) {
        throw new RuntimeException('Missing membership insert.');
    }
    if (!$failConnection && (!in_array('INSERT INTO tin_members (mobile_number,full_name) VALUES (?,?)', $memberQueries, true)
        || !in_array('UPDATE tin_members SET member_id = ? WHERE id = ?', $memberQueries, true))) {
        throw new RuntimeException('Creation must omit empty fields and synchronize member_id.');
    }
}
echo "PASS: SQL debug output is discarded; success and database failure responses are valid JSON.\n";
