<?php
require_once __DIR__ . '/preview_gate.php';
if (!is_file(dirname(__DIR__) . '/smw/db_conn.php')) {
    preview_screen('운영 폴더를 찾지 못했습니다', 'smw와 smwww가 같은 위치에 있는지, smw 안에 db_conn.php가 있는지 확인해 주세요.');
}
if (!extension_loaded('mysqli') || !function_exists('mb_strlen')) {
    preview_screen('PHP 환경을 확인하세요', 'mysqli와 mbstring 확장이 필요합니다.');
}
try {
    // 기존 연결 파일만 사용한다. 운영 앱의 초기화 스크립트는 불러오지 않는다.
    $conn = (static function () {
        require dirname(__DIR__) . '/smw/db_conn.php';
        return $conn;
    })();
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $conn->set_charset('utf8mb4');
    $owner = hash('sha256', __DIR__);
    $check = $conn->query("SHOW TABLES LIKE 'smwtest6\\_state'");
    $status = $check->num_rows ? $conn->query('SELECT owner_id,ready FROM smwtest6_state WHERE id=1')->fetch_assoc() : null;
    if ($check->num_rows && (!$status || $status['owner_id'] !== $owner)) {
        preview_screen('테스트 이름 충돌', '이미 다른 설치에서 사용하는 테이블입니다. 기존 테이블을 변경하지 않았습니다.');
    }
    if (!$status || !(int)$status['ready']) {
        require_once __DIR__ . '/preview_install.php';
        smw_preview_setup($conn, $owner, (bool)$status);
        header('Location: login.php', true, 303);
        exit;
    }
    unset($status,$check,$owner);
} catch (Throwable $failure) {
    $why = [1044=>'DB 접근 권한',1045=>'DB 로그인',1142=>'테이블 생성 또는 조회 권한',1114=>'DB 저장 공간',
        1146=>'필수 테이블',1406=>'기존 데이터 길이',1364=>'기존 테이블 필수 항목',1292=>'기존 날짜 형식',
        1062=>'기존 값 중복',1205=>'잠금 대기 시간'][$failure->getCode()] ?? 'DB 연결 및 테이블 구조';
    preview_screen('테스트 준비 중단', $why . ' 확인이 필요합니다. 오류 번호 ' . (int)$failure->getCode() . ' · 운영 테이블은 삭제하지 마세요.');
}
