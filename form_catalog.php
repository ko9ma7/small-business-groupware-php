<?php
// Business setup keeps its three company-specific starters and their own approval route.
function smw_form_catalog(): array
{
    $starters = smw_form_starters();
    $field = static function (string $label, string $type='text', bool $required=true, string $options=''): array {
        $f = compact('label','type','required');
        if ($type==='choice') $f['options']=$options;
        return $f;
    };
    $choice = static fn(string $label,string $options) => $field($label,'choice',true,$options);
    $form = static fn(string $category,string $name,string $doc_type,array $fields) =>
        compact('category','name','doc_type','fields');
    $hr='인사·근태';
    $money='회계·정산';
    $buy='구매·자산';
    $sales='영업·계약';
    $work='업무·현장';
    return [
        ['category'=>$hr]+$starters['leave'],
        $form($hr,'연장·휴일 근무 신청','draft',[
            $choice('근무 구분','연장,야간,휴일'),$field('근무일','date'),
            $field('시작 시각'),$field('종료 시각'),$field('예정 업무 및 사유','memo'),
        ]),
        $form($hr,'근태 정정 신청','draft',[
            $field('정정 대상일','date'),$choice('대상 기록','출근,퇴근,출퇴근,외근,기타'),
            $field('실제 출퇴근 시각'),$field('정정 사유','memo'),
        ]),
        ['category'=>$hr]+$starters['trip'],
        $form($hr,'증명서 발급 신청','draft',[
            $choice('증명서 종류','재직,경력,급여,기타'),$field('발급 부수','number'),
            $field('제출처 및 용도'),$field('필요일','date'),
        ]),
        $form($money,'지출 결의서','proposal',[
            $field('사용일','date'),$field('지급처'),$choice('비용 구분','교통비,식대,접대비,비품,운반비,외주비,기타'),
            $field('지급 요청액 (원)','number'),$choice('증빙 종류','세금계산서,카드전표,현금영수증,기타'),
            $field('지출 내역 및 사유','memo'),
        ]),
        $form($money,'출장비 정산','proposal',[
            $field('출장지'),$field('출장 기간'),$field('교통비 (원)','number',false),
            $field('숙박·식비 등 (원)','number',false),$field('정산 요청액 (원)','number'),
            $field('영수증 내역 및 특이사항','memo',false),
        ]),
        $form($money,'법인카드 사용 보고','proposal',[
            $field('사용일','date'),$field('가맹점'),$field('사용 금액 (원)','number'),
            $field('관련 부서 또는 프로젝트'),$field('사용 목적 및 참석자','memo'),
        ]),
        $form($money,'선급금 지급 요청','proposal',[
            $field('거래처'),$field('지급 희망일','date'),$field('선급금 (원)','number'),
            $field('정산 예정일','date'),$field('계약 조건과 선지급 사유','memo'),
        ]),
        ['category'=>$buy]+$starters['purchase'],
        $form($buy,'발주 승인 요청','proposal',[
            $field('공급사'),$field('납품 기한','date'),$field('발주 금액 (원)','number'),
            $field('인도 장소'),$field('품목·규격·수량','memo'),$field('견적 비교 및 선정 사유','memo',false),
        ]),
        $form($buy,'자산 반출 신청','draft',[
            $field('자산명·관리번호'),$field('반출 장소'),$field('반출일','date'),
            $field('반납 예정일','date'),$field('반출 목적과 관리 담당자','memo'),
        ]),
        $form($buy,'장비 수리·교체 품의','proposal',[
            $field('장비명·관리번호'),$choice('요청 구분','수리,교체,점검'),$field('희망 조치일','date'),
            $field('예상 비용 (원)','number',false),$field('고장 증상과 업무 영향','memo'),
        ]),
        $form($sales,'견적 제출 승인','proposal',[
            $field('고객사'),$field('견적 제출일','date'),$field('견적 총액 (원)','number'),
            $field('견적 유효 기한','date'),$field('제안 범위와 납기·결제 조건','memo'),
        ]),
        $form($sales,'계약 검토 요청','draft',[
            $field('거래 상대방'),$choice('계약 구분','공급,용역,임대차,비밀유지,기타'),
            $field('체결 예정일','date'),$field('계약 금액 (원)','number',false),
            $field('계약 범위와 기간','memo'),$field('검토가 필요한 조항','memo'),
        ]),
        $form($sales,'납품·검수 완료 보고','draft',[
            $field('거래처'),$field('납품일','date'),$field('검수 담당자'),
            $choice('검수 결과','합격,조건부 합격,보완 필요'),$field('납품 내역과 후속 조치','memo'),
        ]),
        $form($work,'업무 협조 요청','draft',[
            $field('요청 부서 또는 담당자'),$field('완료 희망일','date'),
            $field('요청 배경과 협조 내용','memo'),$field('필요한 결과물','memo'),
        ]),
        $form($work,'회의 결과 보고','draft',[
            $field('회의일','date'),$field('참석자'),$field('안건 및 결정 사항','memo'),
            $field('후속 업무·담당자·기한','memo',false),
        ]),
        $form($work,'현장 작업 계획서','draft',[
            $field('작업 현장'),$field('작업 예정일','date'),$field('작업 책임자'),$field('투입 인원','number'),
            $field('작업 범위와 준비 자재','memo'),$field('위험 요소 및 예방 조치','memo'),
        ]),
        $form($work,'품질 이상·시정 조치 보고','draft',[
            $field('발견일','date'),$field('대상 품목·공정'),$field('조치 담당자'),$field('조치 기한','date'),
            $field('이상 내용과 영향 범위','memo'),$field('초기 대응 및 재발 방지 계획','memo'),
        ]),
    ];
}

// One transactional marker per installation prevents reseeding renamed or deleted forms.
function smw_seed_approval_forms(mysqli $conn): void
{
    $started=false;
    try {
        if ($conn->query("SELECT 1 FROM site_settings WHERE setting_key='smw_form_catalog_83'")->num_rows) return;
        $started=$conn->begin_transaction();
        if (!$started || !$conn->query("INSERT IGNORE INTO site_settings (setting_key, setting_value) VALUES ('smw_form_catalog_83','1')")) {
            throw new RuntimeException('Unable to reserve the approval form catalog.');
        }
        if ($conn->affected_rows===1) {
            $names=$conn->query('SELECT name FROM approval_forms WHERE company_id IS NULL')->fetch_all(MYSQLI_ASSOC);
            $existing=array_map('trim',array_column($names,'name'));
            $insert=$conn->prepare('INSERT INTO approval_forms (name,doc_type,fields_json) VALUES (?,?,?)');
            foreach (smw_form_catalog() as $form) {
                if (in_array($form['name'],$existing,true)) continue;
                $json=smw_form_json(smw_form_fields($form['fields']));
                $insert->bind_param('sss',$form['name'],$form['doc_type'],$json);
                if (!$insert->execute()) throw new RuntimeException('Unable to save a default approval form.');
            }
        }
        $conn->commit();
    } catch (Throwable $e) {
        if ($started) $conn->rollback();
        // Keep free-form drafting and existing installations usable during upgrades.
        error_log('Approval form library: '.$e->getCode());
    }
}
