<?php
// 직접 요청은 실행되지 않는다. 지정된 원본 테이블에서 읽고 고정된 테스트 테이블에만 쓴다.
function smw_preview_setup(mysqli $conn, string $owner, bool $retry): void
{
    $schema = require __DIR__ . '/preview_schema.php';
    $tables = array_column($conn->query("SHOW FULL TABLES WHERE Table_type='BASE TABLE'")->fetch_all(MYSQLI_NUM), 0);
    if (!in_array('users', $tables, true) || !in_array('report_tasks', $tables, true)) {
        preview_screen('원본 확인 필요', '운영 DB에서 users 또는 report_tasks 테이블을 찾지 못했습니다.');
    }
    foreach ($schema as $table=>$ddl) {
        if (!$retry && in_array('smwtest6_' . $table, $tables, true)) {
            preview_screen('테스트 이름 충돌', '같은 이름의 테이블이 이미 있어 복제를 중단했습니다.');
        }
    }
    $counts = $conn->query('SELECT (SELECT COUNT(*) FROM users) AS people,(SELECT COUNT(*) FROM report_tasks) AS reports')->fetch_assoc();
    if (!$counts['people']) preview_screen('빈 계정 목록', '기존 계정이 있는 포털인지 확인하세요.');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || basename($_SERVER['SCRIPT_NAME']) !== 'login.php'
        || empty($_POST['preview_install']) || empty($_POST['backup'])
        || !hash_equals($_SESSION['preview_nonce'], (string)($_POST['preview_nonce'] ?? ''))) {
        preview_screen('기존 자료로 테스트 시작',
            "직원 {$counts['people']}명 · 업무 {$counts['reports']}건\n\n현재 DB 안에 smwtest6_로 시작하는 테스트 테이블을 만듭니다. 직원 계정과 업무 자료를 한 번 복제하며 이후의 변경은 양쪽에 동기화되지 않습니다.\n\n기존 첨부는 원본을 열람합니다. 개인 메시지, 보안 로그, 외부 API 키는 복제하지 않습니다. 복제 중에는 창을 닫지 마세요.", 'install');
    }
    if (!$retry) {
        $conn->query('CREATE TABLE smwtest6_state (id INT PRIMARY KEY,owner_id CHAR(64) NOT NULL,ready TINYINT NOT NULL DEFAULT 0,created_at DATETIME NULL) ENGINE=InnoDB');
        $conn->query("INSERT INTO smwtest6_state(id,owner_id) VALUES(1,'$owner')");
    }
    // DDL은 MySQL에서 암묵적으로 커밋되므로 데이터 복제와 분리한다.
    foreach ($schema as $ddl) $conn->query($ddl);
    $conn->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $conn->begin_transaction();
    try {
        $state = $conn->query('SELECT ready FROM smwtest6_state WHERE id=1 FOR UPDATE')->fetch_assoc();
        if ((int)$state['ready']) {
            $conn->rollback();
            return;
        }
        foreach ($schema as $table=>$ddl) {
            if (str_starts_with($table, 'erp_') || !in_array($table, $tables, true) || in_array($table, ['login_attempts','audit_logs','direct_messages','direct_message_files'], true)) continue;
            smw_preview_copy($conn, $table);
        }
        if (!$conn->query('SELECT id FROM smwtest6_users LIMIT 1')->num_rows) throw new RuntimeException();
        $conn->query("INSERT INTO smwtest6_site_settings (setting_key,setting_value) VALUES ('registration_enabled','0')");
        $conn->query('UPDATE smwtest6_state SET ready=1,created_at=NOW() WHERE id=1');
        $conn->commit();
    } catch (Throwable $error) {
        $conn->rollback();
        throw $error;
    }
}

function smw_preview_copy(mysqli $conn, string $table): void
{
    $target = 'smwtest6_' . $table;
    $sourceCols = array_column($conn->query("SHOW COLUMNS FROM `$table`")->fetch_all(MYSQLI_ASSOC),'Field');
    $dest = $conn->query("SHOW COLUMNS FROM `$target`")->fetch_all(MYSQLI_ASSOC);
    $columns = array_values(array_intersect(array_column($dest,'Field'), $sourceCols));
    $pk = array_column(array_filter($dest,static fn($col)=>$col['Key']==='PRI'),'Field');
    if (!$columns || !$pk || array_diff($pk,$columns)) throw new RuntimeException('schema', 1364);
    $list = '`' . implode('`,`',$columns) . '`';
    $order = '`' . implode('`,`',$pk) . '`';
    $where = $table === 'site_settings' ? "WHERE setting_key IN ('portal_name','portal_company_label','weekly_meeting_weekday','weekly_period_basis','approval_timeout')" : '';
    $marks = implode(',',array_fill(0,count($columns),'?'));
    $insert = $conn->prepare("INSERT INTO `$target` ($list) VALUES ($marks)");
    $types = str_repeat('s', count($columns));
    // 일반 SELECT로 읽어서 INSERT ... SELECT가 원본 행에 거는 잠금을 피한다.
    for ($offset=0; ; $offset+=100) {
        $result = $conn->query("SELECT $list FROM `$table` $where ORDER BY $order LIMIT 100 OFFSET $offset");
        while ($row = $result->fetch_assoc()) {
            if ($table === 'attachments' && strpos($row['file_path'] ?? '', 'uploads/') === 0) {
                $row['file_path'] = '../smw/' . $row['file_path'];
            }
            foreach (['content','result_content'] as $field) {
                if (isset($row[$field])) {
                    $row[$field] = str_replace(['src="uploads/',"src='uploads/"], ['src="../smw/uploads/',"src='../smw/uploads/"], $row[$field]);
                }
            }
            $values = array_values($row);
            $insert->bind_param($types, ...$values);
            $insert->execute();
        }
        if ($result->num_rows < 100) break;
    }
    $insert->close();
}
