<?php
// 파일명: /smw/upload_image.php
require_once __DIR__ . '/portal_session.php';
error_reporting(0);
ini_set('display_errors', 0);
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/security.php';

if (!isset($_SESSION['uid'])) { 
    echo json_encode(["success" => false, "message" => "권한이 없습니다."]);
    exit; 
}
require __DIR__ . '/db_conn.php';
require_once __DIR__ . '/module_options.php';
smw_module_guard($conn);
smw_verify_csrf();
$source = $_GET['source'] ?? '';
if ($source !== '' && (!in_array($source, ['approval','daily','board'], true) || !smw_module_enabled($source))) {
    http_response_code(403);
    echo json_encode(['success'=>false,'message'=>'사용이 중지된 기능입니다.']);
    exit;
}

$upload_dir = 'uploads/boards/';
if (!is_dir($upload_dir)) {
    @mkdir($upload_dir, 0777, true);
}

if (!isset($_FILES['file'])) {
    echo json_encode(["success" => false, "message" => "파일이 정상적으로 수신되지 않았습니다."]);
    exit;
}

$file = $_FILES['file'];
[$valid, $validationMessage, $ext] = smw_validate_upload($file, 'image');
if (!$valid) {
    echo json_encode(["success" => false, "message" => $validationMessage]);
    exit;
}

$file_tmp = $file['tmp_name'];
$dest_path = '';
$img = null;
if ($source === 'approval' && $ext === 'webp') {
    // Already converted in the editor. Avoid a second lossy encode.
    if (!@getimagesize($file_tmp)) {
        echo json_encode(['success'=>false,'message'=>'이미지를 읽을 수 없습니다.']);
        exit;
    }
} elseif (($ext === 'jpg' || $ext === 'jpeg') && function_exists('imagecreatefromjpeg')) {
    $img = @imagecreatefromjpeg($file_tmp);
} elseif ($ext === 'png' && function_exists('imagecreatefrompng')) {
    $img = @imagecreatefrompng($file_tmp);
    if ($img) {
        @imagepalettetotruecolor($img);
        @imagealphablending($img, true);
        @imagesavealpha($img, true);
    }
} elseif ($ext === 'webp' && function_exists('imagecreatefromwebp')) {
    $img = @imagecreatefromwebp($file_tmp);
}

if ($img && function_exists('imagewebp')) {
    $dest_path = $upload_dir . smw_safe_upload_name('webp');
    $saved = @imagewebp($img, $dest_path, 80);
    @imagedestroy($img);
} elseif ($source === 'approval' && $ext !== 'webp') {
    echo json_encode(['success'=>false,'message'=>'본문 이미지를 WebP로 변환하지 못했습니다.']);
    exit;
} else {
    $dest_path = $upload_dir . smw_safe_upload_name($ext);
    $saved = move_uploaded_file($file_tmp, $dest_path);
}

if ($saved && is_file($dest_path)) {
    echo json_encode(["success" => true, "url" => $dest_path]);
    exit;
}
echo json_encode(["success" => false, "message" => "이미지 변환 및 저장에 실패했습니다."]);
