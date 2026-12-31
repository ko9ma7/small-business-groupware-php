<?php
require_once __DIR__ . '/security.php';

function smw_approval_bytes(string $setting): int
{
    $setting = strtolower(trim($setting));
    $unit = ['g'=>1073741824, 'm'=>1048576, 'k'=>1024][substr($setting,-1)] ?? 1;
    return max(0, (int)$setting * $unit);
}

function smw_approval_limits(): array
{
    $perFile = smw_approval_bytes(ini_get('upload_max_filesize'));
    $post = smw_approval_bytes(ini_get('post_max_size'));
    return [
        'count'=>min(20, (int)ini_get('max_file_uploads')),
        'file'=>min(SMW_ATTACHMENT_MAX_BYTES, $perFile ?: SMW_ATTACHMENT_MAX_BYTES),
        'post'=>min(52428800, $post ?: 52428800),
        'gd'=>function_exists('imagewebp') && function_exists('imagecreatefromjpeg'),
    ];
}

function smw_approval_uploads(array $files, $expected, array $limits): array
{
    $names = $files['name'] ?? [];
    if (!is_array($names) || !is_scalar($expected) || !ctype_digit((string)$expected)
        || (int)$expected !== count($names) || count($names) > $limits['count']) {
        throw new DomainException('첨부한 파일 수와 서버에 도착한 파일 수가 다릅니다. 페이지 수와 용량을 확인해 주세요.');
    }
    $result = [];
    $total = 0;
    foreach ($names as $i => $name) {
        $file = [];
        foreach (['name','size','tmp_name','error'] as $key) {
            if (!isset($files[$key][$i]) || !is_scalar($files[$key][$i])) {
                throw new DomainException('첨부파일을 다시 선택해 주세요.');
            }
            $file[$key] = $files[$key][$i];
        }
        $total += (int)$file['size'];
        if ($file['size'] > $limits['file'] || $total > $limits['post'] || $file['error'] !== UPLOAD_ERR_OK) {
            throw new DomainException('첨부 전송이 완료되지 않았습니다. 파일 용량과 연결 상태를 확인해 주세요.');
        }
        [$valid,$reason,$ext] = smw_validate_upload($file);
        if (!$valid) throw new DomainException($name.' · '.$reason);
        if ($ext === 'pdf' || (in_array($ext,['jpg','jpeg','png'],true) && !$limits['gd'])) {
            throw new DomainException('PDF와 이미지를 WebP로 변환한 뒤 상신해야 합니다. 새로고침 후 다시 선택해 주세요.');
        }
        if (in_array($ext,['webp','jpg','jpeg','png'],true)) {
            $image = @getimagesize($file['tmp_name']);
            if (!$image || min($image[0],$image[1]) < 1 || max($image[0],$image[1]) > 3000) {
                throw new DomainException('첨부 이미지가 손상되었거나 해상도가 너무 높습니다.');
            }
        }
        $file['ext'] = $ext;
        $result[] = $file;
    }
    return $result;
}

function smw_store_approval_files(mysqli $conn, int $documentId, array $files, array &$moved): void
{
    if (!$files) return;
    $directory = __DIR__ . '/uploads/documents/';
    if (!is_dir($directory) && !@mkdir($directory,0755,true) && !is_dir($directory)) {
        throw new DomainException('증빙 폴더에 쓸 수 없습니다. 관리자에게 폴더 권한을 확인해 달라고 요청하세요.');
    }
    $insert = $conn->prepare("INSERT INTO attachments (reference_type,reference_id,original_name,file_path,file_size)
                              VALUES ('document',?,?,?,?)");
    foreach ($files as $file) {
        $ext = $file['ext'];
        $convert = in_array($ext,['jpg','jpeg','png'],true);
        $storedExt = $convert ? 'webp' : $ext;
        $stem = pathinfo(str_replace('\\','/',$file['name']), PATHINFO_FILENAME);
        $name = mb_substr(preg_replace('/[\x00-\x1F\x7F]/u','',$stem) ?: '첨부',0,230).'.'.$storedExt;
        $leaf = smw_safe_upload_name($storedExt);
        $path = $directory.$leaf;
        $relative = 'uploads/documents/'.$leaf;
        $moved[] = $path;
        if ($convert) {
            $image = $ext === 'png' ? @imagecreatefrompng($file['tmp_name']) : @imagecreatefromjpeg($file['tmp_name']);
            $ok = $image && imagewebp($image,$path,91);
            unset($image);
        } else {
            $ok = move_uploaded_file($file['tmp_name'],$path);
        }
        $bytes = $ok && is_file($path) ? filesize($path) : 0;
        if (!$bytes || $bytes > SMW_ATTACHMENT_MAX_BYTES || ($convert && !@getimagesize($path))) {
            throw new DomainException('첨부파일을 저장하지 못해 상신을 취소했습니다. 용량과 폴더 권한을 확인해 주세요.');
        }
        $insert->bind_param('issi',$documentId,$name,$relative,$bytes);
        $insert->execute();
    }
}
