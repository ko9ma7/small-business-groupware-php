<?php
require_once __DIR__.'/../approval_files.php';
if (smw_approval_bytes(' 2M ') !== 2097152 || smw_approval_bytes('32k') !== 32768 ||
    smw_approval_bytes('0') !== 0 || smw_approval_bytes('1G') !== 1073741824) {
    throw new RuntimeException('서버 전송 한도 계산 실패');
}
$limits = ['file'=>1024, 'post'=>2048, 'count'=>2, 'gd'=>false];
if (smw_approval_uploads([], '0', $limits) !== []) throw new RuntimeException('첨부 없는 상신 실패');
$partial = ['name'=>['quote.webp'],'error'=>[UPLOAD_ERR_PARTIAL],'size'=>[55],'tmp_name'=>['']];
foreach ([
    [[], '1'], [[], ['0']], [[], '-1'], [['name'=>'quote.webp'],1],
    [['name'=>['1','2','3']],3], [$partial,1], [$partial,2],
    [['name'=>['missing.webp']],1], [array_replace($partial,['size'=>[1025],'error'=>[UPLOAD_ERR_OK]]),1],
] as [$files,$count]) {
    try {
        smw_approval_uploads($files,$count,$limits);
        throw new RuntimeException('불완전한 첨부로 상신을 허용했습니다.');
    } catch (DomainException $expected) {}
}
echo "Approval file validation passed\n";
