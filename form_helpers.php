<?php
require_once __DIR__.'/form_catalog.php';
const SMW_DOC_TYPES = ['draft'=>'일반 기안서', 'proposal'=>'비용 품의서', 'leave'=>'휴가 신청서'];
const SMW_FIELD_TYPES = ['text'=>'한 줄', 'memo'=>'여러 줄', 'number'=>'숫자', 'date'=>'날짜', 'choice'=>'목록 선택'];

const SMW_FORM_EVIDENCE = ['optional'=>'첨부 선택', 'required'=>'첨부 필수', 'off'=>'첨부 사용 안 함'];

function smw_form_check_evidence(string $policy, int $count): void
{
    if (!isset(SMW_FORM_EVIDENCE[$policy])) throw new DomainException('증빙 설정을 확인해 주세요.');
    if ($policy === 'required' && !$count) throw new DomainException('견적서 또는 증빙 파일을 한 개 이상 첨부해 주세요.');
    if ($policy === 'off' && $count) throw new DomainException('이 양식은 별도 증빙 첨부를 사용하지 않습니다.');
}

function smw_form_starters(): array
{
    return [
        'purchase'=>['name'=>'구매 품의', 'doc_type'=>'proposal', 'fields'=>[
            ['label'=>'품목', 'type'=>'text', 'required'=>true],
            ['label'=>'예상 금액 (원)', 'type'=>'number', 'required'=>true],
            ['label'=>'구매 사유', 'type'=>'memo', 'required'=>true],
            ['label'=>'희망 납기일', 'type'=>'date', 'required'=>false],
        ]],
        'leave'=>['name'=>'연차·휴가 신청', 'doc_type'=>'leave', 'fields'=>[
            ['label'=>'휴가 종류', 'type'=>'choice', 'options'=>'연차,오전 반차,오후 반차,경조 휴가,기타', 'required'=>true],
            ['label'=>'업무 인계자', 'type'=>'text', 'required'=>false],
        ]],
        'trip'=>['name'=>'출장 신청', 'doc_type'=>'draft', 'fields'=>[
            ['label'=>'출장지', 'type'=>'text', 'required'=>true],
            ['label'=>'출장일', 'type'=>'date', 'required'=>true],
            ['label'=>'업무 목적', 'type'=>'memo', 'required'=>true],
        ]],
    ];
}

function smw_form_fields(array $fields): array
{
    if (!$fields || count($fields) > 30) throw new DomainException('입력 항목은 1~30개로 구성해 주세요.');
    $result = [];
    foreach ($fields as $f) {
        $label = trim((string)($f['label'] ?? ''));
        $type = (string)($f['type'] ?? '');
        if ($label === '' || mb_strlen($label) > 50 || !isset(SMW_FIELD_TYPES[$type])) {
            throw new DomainException('모든 항목에 이름(50자 이내)과 형식을 지정해 주세요.');
        }
        if (in_array($label, array_column($result, 'label'), true)) throw new DomainException('같은 이름의 항목이 있습니다.');
        $field = ['label'=>$label, 'type'=>$type, 'required'=>!empty($f['required'])];
        if ($type === 'choice') {
            $options = array_map('trim', explode(',', (string)($f['options'] ?? '')));
            if (count($options) < 2 || count($options) > 20 || in_array('', $options, true)
                || count(array_unique($options)) !== count($options) || max(array_map('mb_strlen', $options)) > 50) {
                throw new DomainException('선택지는 서로 다른 값 2~20개를 쉼표로 구분하세요. 각 값은 50자까지 가능합니다.');
            }
            $field['options'] = implode(',', $options);
        }
        $result[] = $field;
    }
    return $result;
}

function smw_form_date(string $date): bool
{
    return preg_match('/^([1-9][0-9]{3})-(\d{2})-(\d{2})$/D', $date, $parts)
        && checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]);
}

function smw_form_snapshot(array $form, array $values): string
{
    $title = ($form['company_name'] ? $form['company_name'] . ' · ' : '') . $form['name'];
    $html = '<h3>' . smw_h($title) . '</h3><table><tbody>';
    foreach ($form['fields'] as $i => $field) {
        $value = $values[$i] ?? '';
        if (!is_string($value)) throw new DomainException('항목 입력값을 확인해 주세요.');
        $value = trim($value);
        $limit = $field['type'] === 'memo' ? 3000 : 200;
        if (($field['required'] && $value === '') || mb_strlen($value) > $limit ||
            ($value !== '' && (($field['type'] === 'date' && !smw_form_date($value))
                || ($field['type'] === 'choice' && !in_array($value, explode(',', $field['options']), true))
                || ($field['type'] === 'number' && !preg_match('/^-?\d+(\.\d+)?$/D', $value))))) {
            throw new DomainException('입력 내용을 확인해 주세요. ' . $field['label']);
        }
        if ($field['type'] === 'number' && preg_match('/(금액|단가|예산|비용).*원/u', $field['label'])) {
            // Keep all digits, including decimal places, without converting to a float.
            $parts = explode('.', $value);
            $parts[0] = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $parts[0]);
            $value = implode('.', $parts);
        }
        $html .= '<tr><th>' . smw_h($field['label']) . '</th><td>' . nl2br(smw_h($value)) . '</td></tr>';
    }
    return $html . '</tbody></table>';
}

// An unconfigured installation retains the previous free-text draft flow.
function smw_approval_forms(mysqli $conn, ?int $authorId): ?array
{
    smw_seed_approval_forms($conn);
    $sql = "SELECT f.*, c.name AS company_name, (t.setting_key IS NOT NULL) AS trashed,
            COALESCE(e.setting_value,'optional') AS evidence_policy
        FROM approval_forms f LEFT JOIN companies c ON c.id=f.company_id
        LEFT JOIN site_settings e ON e.setting_key=CONCAT('smw_evidence_', f.id)
        LEFT JOIN site_settings t ON t.setting_key=CONCAT('smw_form_trash_', f.id)";
    if ($authorId !== null) {
        $sql .= " WHERE f.is_active=1 AND t.setting_key IS NULL AND (f.company_id IS NULL OR (c.is_active=1 AND EXISTS (
            SELECT 1 FROM user_org_assignments a WHERE a.company_id=f.company_id AND a.user_id=$authorId)))";
    }
    try {
        $records = $conn->query($sql . ' ORDER BY f.is_active DESC, c.name, f.name, f.id');
        if (!$records) return null;
    } catch (mysqli_sql_exception $e) {
        if ($e->getCode() !== 1146) throw $e;
        return null;
    }
    $forms = [];
    $categories = array_column(smw_form_catalog(), 'category', 'name');
    $specific = [];
    while ($row = $records->fetch_assoc()) {
        $row['category'] = $categories[$row['name']] ?? '직접 만든 양식';
        if ($row['company_id']) $specific[$row['name']] = true;
        $row['fields'] = smw_form_fields((array)json_decode($row['fields_json'], true));
        unset($row['fields_json']);
        $forms[$row['id']] = $row;
    }
    if ($authorId !== null) {
        // Prefer a company route over the common starter when both are visible.
        foreach ($forms as $id=>$form) {
            if (!$form['company_id'] && isset($specific[$form['name']], $categories[$form['name']])) unset($forms[$id]);
        }
    }
    return $forms;
}

function smw_form_json($value): string
{
    return json_encode($value, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
}
