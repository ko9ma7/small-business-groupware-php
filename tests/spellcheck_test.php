<?php
require_once __DIR__ . '/../spellcheck_helpers.php';
function check_spell($value) {
    if (!$value) throw new RuntimeException('Unexpected spellcheck result');
}
$text = "검토중\n검토중";
$change = ['origin'=>['content'=>'검토중','begin_offset'=>strlen("검토중\n")],
    'revised'=>'검토 중','nested'=>[['origin'=>['content'=>'검토'],'revised'=>'검토']]];
$result = smw_bareun_issues(['revised'=>"검토중\n검토 중", 'revised_blocks'=>[$change]], $text);
check_spell(count($result) === 1 && $result[0]['start'] === 4 && $result[0]['revised'] === '검토 중');
$result = smw_bareun_issues(['revised'=>"검토중\n검토 중"], $text);
check_spell(count($result) === 1 && $result[0]['start'] === 4);
check_spell(!smw_bareun_issues(['revised'=>$text], $text));
check_spell(!smw_bareun_issues(['revised'=>"검토 중 검토 중"], $text));
$result = smw_bareun_issues(['revised'=>'도면 A1 검토 중','revisedBlocks'=>[
    ['origin'=>['content'=>'검토중','beginOffset'=>strlen('도면 A1 ')], 'revised'=>'검토 중',
    'revisions'=>[['helpId'=>7]]]],'helps'=>[7=>['comment'=>'띄어쓰기']]], '도면 A1 검토중');
check_spell($result[0]['help'] === '띄어쓰기' && $result[0]['original'] === '검토중');
echo "spellcheck checks passed\n";
