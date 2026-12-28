<?php
require_once __DIR__ . '/lab_gate.php';
$lab = require __DIR__ . '/lab_config.php';
if (!function_exists('mysqli_report') || !function_exists('mb_strlen')) {
    smw_lab_notice('PHP 확장 확인', '호스팅에서 mysqli와 mbstring을 사용할 수 있는지 확인하세요.');
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$labStage = 'connect';
try {
    $conn = new mysqli($lab['host'], $lab['user'], $lab['password'], $lab['database']);
    $conn->set_charset('utf8mb4');
    $labStage = 'inspect';
    $tables = array_column($conn->query('SHOW TABLES')->fetch_all(MYSQLI_NUM), 0);
    if (!$tables) {
        $labStage = 'install';
        // 첫 요청만 초기화한다. 기존 테이블이 하나라도 있으면 설치 SQL을 실행하지 않는다.
        $conn->query("CREATE TABLE smw_test_install (instance_id CHAR(64) PRIMARY KEY, ready TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB");
        $conn->query("INSERT INTO smw_test_install(instance_id) VALUES ('$labId')");
        $sql = require __DIR__ . '/lab_schema.php';
        $conn->multi_query($sql);
        while ($conn->more_results()) $conn->next_result();
        $conn->query("UPDATE smw_test_install SET ready=1 WHERE instance_id='$labId'");
    } elseif (!in_array('smw_test_install', $tables, true)
        || !$conn->query("SELECT 1 FROM smw_test_install WHERE instance_id='$labId' AND ready=1")->num_rows) {
        smw_lab_notice('설치 중단 · 기존 DB 보호', '이 폴더에서 설치한 테스트 DB가 아닙니다. 기존 테이블을 삭제하지 말고 별도 빈 DB를 지정하세요.');
    }
} catch (Throwable $e) {
    if ($labStage === 'connect') smw_lab_notice('테스트 DB 연결 실패', 'lab_config.php의 DB 호스트, 이름, 계정, 비밀번호와 해당 DB의 접근 권한을 확인하세요.');
    if ($labStage === 'inspect') smw_lab_notice('테스트 DB 확인 실패', '테이블 조회 권한과 테스트 DB 설정을 확인하세요.');
    smw_lab_notice('테스트 테이블 설치 실패', '테이블 생성 권한과 lab_schema.php 업로드 여부를 확인하세요. 일부 테이블이 만들어졌을 수 있습니다. 기존 자료를 삭제하지 마세요.');
}
unset($lab, $sql, $tables);
