<?php
// View functions only. Authorization and all stock changes are handled by erp.php.
function erp_catalog(array $v): void
{
    if ($v['tab'] === 'access') {
        if ($v['admin']) erp_team_access($v);
    } elseif ($v['tab'] === 'stock') {
        erp_stock_ledger($v);
    } else {
        erp_master_list($v);
    }
}

function erp_catalog_heading(string $title, string $search, array $filters = []): void
{
    ?>
    <div class="erp-row ec-toolbar">
        <h2><?= smw_h($title) ?></h2>
        <div class="erp-row ec-search" hidden>
            <input type="search" aria-label="<?= smw_h($search) ?> 검색" placeholder="<?= smw_h($search) ?> 검색" autocomplete="off">
            <?php if ($filters): ?>
                <select aria-label="<?= smw_h($title) ?> 표시 범위">
                    <option value="">전체</option>
                    <?php foreach ($filters as $value => $label): ?>
                        <option value="<?= smw_h($value) ?>"><?= smw_h($label) ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
            <span role="status" class="erp-muted"></span>
        </div>
    </div>
    <?php
}

function erp_master_form(array $v, array $record): void
{
    $partner = $v['tab'] === 'partners';
    $kind = $partner ? '거래처' : '품목';
    $action = $partner ? 'save_partner' : 'save_item';
    $failed = ($v['old']['action'] ?? '') === $action;
    $data = $failed ? $v['old'] : $record;
    $editing = !empty($data['id']);
    $locked = !$partner && (!empty($record['has_moves']) || !empty($record['has_lines']));
    $fields = ['code' => ['코드', 32], 'name' => [$kind . '명', 100]];
    if ($partner) {
        $fields += ['biz_no' => ['사업자등록번호', 100], 'contact' => ['담당자', 100],
            'phone' => ['전화번호', 100, 'tel'], 'email' => ['이메일', 100, 'email'],
            'address' => ['주소', 255], 'memo' => ['메모', 255]];
    } else {
        $fields += ['spec' => ['규격', 100], 'unit' => ['단위', 12],
            'cost' => ['매입 단가 (원)', 1000000000, 'number'], 'price' => ['판매 단가 (원)', 1000000000, 'number'],
            'min_stock' => ['안전 재고', 1000000, 'number']];
    }
    ?>
    <details class="erp-panel ec-entry" <?= $editing || $failed || !$v[$v['tab']] || isset($_GET['new']) ? 'open' : '' ?>>
        <summary><?= $editing ? $kind . ' 수정' : '새 ' . $kind . ' 등록' ?></summary>
        <form method="post">
            <?= erp_fields($action) ?>
            <input type="hidden" name="id" value="<?= (int)($data['id'] ?? 0) ?>">
            <input type="hidden" name="version" value="<?= (int)($data['version'] ?? 0) ?>">
            <?php if (!$partner && !$editing): ?>
            <div class="ec-presets" hidden>
                <label>기본 품목 불러오기
                    <select id="ecPreset">
                        <option value="">품목 선택</option>
                        <?php foreach ([
                            '자재·부품'=>[['MAT','강판','장'],['BAR','환봉','본'],['PIPE','배관 자재','m'],['ELEC','전장 부품','개'],['MTR','모터','대'],['BOLT','체결 부품','봉'],['PKG','포장재','박스']],
                            '작업·용역'=>[['DSN','설계비','건'],['MCH','외주 가공비','건'],['INST','현장 설치비','식'],['LAB','작업 인건비','인일'],['DEL','운송비','회'],['SVC','유지보수비','월']]
                        ] as $group=>$choices): ?>
                        <optgroup label="<?= $group ?>">
                            <?php foreach ($choices as [$prefix,$title,$unit]): ?>
                            <option value="<?= $prefix ?>" data-unit="<?= $unit ?>" data-tracked="<?= $group==='자재·부품'?'1':'0' ?>"><?= $title ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button type="button" class="erp-btn" id="ecApply" disabled>입력란에 적용</button>
                <small>코드·품목명·단위·재고 관리만 채워집니다. 규격과 단가를 확인한 뒤 등록하세요.</small>
            </div>
            <?php endif; ?>
            <div class="ec-fields">
                <?php foreach ($fields as $name => $field):
                    [$label, $max] = $field;
                    $type = $field[2] ?? 'text';
                    $required = in_array($name, ['code', 'name', 'unit'], true) || $type === 'number';
                    $value = $data[$name] ?? ($type === 'number' ? '0' : ($name === 'unit' ? '개' : ''));
                    ?>
                    <label class="erp-field <?= $max === 255 ? 'ec-wide' : '' ?>">
                        <span><?= smw_h($label) ?><?= $required ? ' *' : '' ?></span>
                        <input type="<?= $type ?>" name="<?= $name ?>" value="<?= smw_h(is_scalar($value) ? $value : '') ?>"
                            <?= $type === 'number' ? 'min="0" step="1" inputmode="numeric" max="' . $max . '"' : 'maxlength="' . $max . '"' ?>
                            <?= $required ? 'required' : '' ?>>
                    </label>
                <?php endforeach; ?>
            </div>
            <div class="erp-row ec-options">
                <label><input type="checkbox" name="active" value="1" <?= !$editing && !$failed || !empty($data['active']) ? 'checked' : '' ?>> 사용 중</label>
                <?php if (!$partner): ?>
                    <?php if ($locked): ?>
                        <?php if ($record['tracked']): ?><input type="hidden" name="tracked" value="1"><?php endif; ?>
                        <span class="erp-muted"><?= $record['tracked'] ? '재고 관리' : '재고 미관리' ?> · 문서나 입출고 기록이 있어 변경할 수 없습니다.</span>
                    <?php else: ?>
                        <label><input type="checkbox" name="tracked" value="1" <?= !$editing && !$failed || !empty($data['tracked']) ? 'checked' : '' ?>> 재고 관리</label>
                        <span class="erp-muted">서비스·용역은 재고 관리를 해제하세요. 기초 수량은 재고 화면에서 등록합니다.</span>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
            <div class="erp-row ec-save">
                <span class="erp-muted">* 필수 항목</span>
                <?php if ($editing || $failed || isset($_GET['new'])): ?>
                    <a class="erp-btn" href="<?= smw_h(erp_url($v['tab'])) ?>">취소</a>
                <?php endif; ?>
                <button class="erp-btn primary"><?= $editing ? '변경 저장' : $kind . ' 등록' ?></button>
            </div>
        </form>
    </details>
    <?php
}

function erp_master_list(array $v): void
{
    $tab = $v['tab'];
    $partner = $tab === 'partners';
    $kind = $partner ? '거래처' : '품목';
    $rows = $v[$tab];
    $id = (int)($_GET['edit'] ?? 0);
    if ($v['write']) {
        if ($id && !isset($rows[$id])) {
            echo '<p role="alert">이 회사에서 수정할 대상을 찾을 수 없습니다.</p>';
        } else {
            erp_master_form($v, $rows[$id] ?? []);
        }
    }
    $filters = ['active' => '사용 중', 'inactive' => '사용 중지'];
    if (!$partner) $filters += ['low' => '안전 재고 이하', 'service' => '재고 미관리'];
    ?>
    <section class="erp-panel ec-list" <?= $partner?'':'id="item-list"' ?>>
        <?php erp_catalog_heading($kind . ' 목록', $partner ? '거래처·담당자·연락처' : '품목명·코드·규격', $filters); ?>
        <?php if (!$rows): ?>
            <p class="ec-empty">등록된 <?= $partner ? '거래처가' : '품목이' ?> 없습니다.</p>
        <?php else: ?>
        <?php if (!$partner): ?>
        <div class="ec-count-actions erp-row" hidden>
            <button class="erp-btn" type="button" id="ecCount">재고 실사표 인쇄</button>
            <small>목록에 보이는 사용 중인 재고 관리 품목만 인쇄합니다. 단가는 표시하지 않습니다.</small>
        </div>
        <div id="ecPaper">
            <h2>재고 실사표　<?= smw_h($v['company']['name']) ?></h2>
            <p><?= date('Y.m.d H:i') ?> 기준　　　 실사일 __________________　 담당자 __________________</p>
            <table class="erp-table"><thead><tr><th>품목명 / 코드</th><th>규격 / 단위</th><th>현재고 / 안전 재고</th><th>실사 수량</th><th>차이 / 비고</th></tr></thead><tbody></tbody></table>
        </div>
        <?php endif; ?>
        <table class="erp-table ec-table">
            <thead><tr><th><?= $kind ?>명 / 코드</th>
                <?php if ($partner): ?><th>사업자등록번호</th><th>담당자 / 연락처</th><th>주소 / 메모</th>
                <?php else: ?><th>규격 / 단위</th><th class="ec-num">매입 단가</th><th class="ec-num">판매 단가</th><th class="ec-num">현재고 / 안전 재고</th><?php endif; ?>
                <th>상태</th><?php if ($v['write']): ?><th>관리</th><?php endif; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $row):
                $tracked = !$partner && $row['tracked'];
                $low = $tracked && $row['active'] && $row['stock'] <= $row['min_stock'];
                ?>
                <tr id="entry-<?= (int)$row['id'] ?>" data-state="<?= $row['active'] ? 'active' : 'inactive' ?><?= $low ? ' low' : '' ?><?= !$partner && !$tracked ? ' service' : '' ?>">
                    <th scope="row"><?php if ($partner): ?><a href="<?= smw_h(erp_url('docs',['partner_id'=>$row['id']])) ?>"><?= smw_h($row['name']) ?></a><?php else: ?><?= smw_h($row['name']) ?><?php endif; ?><small><?= smw_h($row['code']) ?></small></th>
                    <?php if ($partner): ?>
                        <td data-label="사업자번호"><?= smw_h($row['biz_no'] ?: '—') ?></td>
                        <td data-label="담당자 / 연락처"><?= smw_h($row['contact'] ?: '—') ?><small><?= smw_h($row['phone']) ?></small><small><?= smw_h($row['email']) ?></small></td>
                        <td data-label="주소 / 메모"><?= smw_h($row['address'] ?: '—') ?><small><?= smw_h($row['memo']) ?></small></td>
                    <?php else: ?>
                        <td data-label="규격 / 단위"><?= smw_h($row['spec'] ?: '—') ?><small><?= smw_h($row['unit']) ?></small></td>
                        <td data-label="매입 단가" class="ec-num"><?= number_format($row['cost']) ?>원</td>
                        <td data-label="판매 단가" class="ec-num"><?= number_format($row['price']) ?>원</td>
                        <td data-label="현재고 / 안전 재고" class="ec-num">
                            <?php if ($tracked): ?>
                                <a href="<?= smw_h(erp_url('stock', ['item_id' => $row['id']])) ?>"><?= number_format($row['stock']) ?> / <?= number_format($row['min_stock']) ?> <?= smw_h($row['unit']) ?></a>
                                <?php if ($low): ?><small class="ec-low">안전 재고 이하</small><?php endif; ?>
                            <?php else: ?>미관리<?php endif; ?>
                        </td>
                    <?php endif; ?>
                    <td data-label="상태"><?= $row['active'] ? '사용 중' : '사용 중지' ?></td>
                    <?php if ($v['write']): ?>
                        <td data-label="관리"><a class="erp-btn" href="<?= smw_h(erp_url($tab, ['edit' => $row['id']])) ?>" aria-label="<?= smw_h($row['name']) ?> 수정">수정</a></td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p class="ec-empty" hidden>조건에 맞는 항목이 없습니다.</p>
        <?php endif; ?>
    </section>
    <?php
}

function erp_stock_ledger(array $v): void
{
    $old = ($v['old']['action'] ?? '') === 'adjust' ? $v['old'] : [];
    $id = (int)($old['item_id'] ?? $_GET['item_id'] ?? 0);
    $items = array_filter($v['items'], fn($item) => $item['tracked']);
    $item = $items[$id] ?? null;
    ?>
    <section class="erp-panel ec-stock" id="stock-item">
        <h2>품목별 재고</h2>
        <?php if (!$items): ?>
            <p class="erp-muted">재고 관리 대상으로 등록된 품목이 없습니다.</p>
            <?php if ($v['write']): ?><a class="erp-btn" href="<?= smw_h(erp_url('items', ['new'=>1])) ?>">품목 등록</a><?php endif; ?>
        <?php else: ?>
        <form method="get" class="erp-row ec-stock-select">
            <input type="hidden" name="company" value="<?= (int)$v['company']['id'] ?>">
            <input type="hidden" name="tab" value="stock">
            <label class="erp-field">품목 선택
                <select name="item_id">
                    <option value="0">전체 품목</option>
                    <?php foreach ($items as $i): ?>
                        <option value="<?= (int)$i['id'] ?>" <?= $id === (int)$i['id'] ? 'selected' : '' ?>><?= smw_h($i['name'] . ' · ' . $i['code']) ?> (<?= number_format($i['stock']) ?><?= smw_h($i['unit']) ?>)<?= $i['active'] ? '' : ' · 사용 중지' ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button class="erp-btn primary">조회</button>
        </form>
        <p class="erp-muted" data-reselect role="status" hidden>선택한 품목의 재고를 보려면 조회를 누르세요.</p>
        <?php if ($item): ?>
            <p><strong><?= smw_h($item['name']) ?></strong> · 현재고 <b><?= number_format($item['stock']) ?><?= smw_h($item['unit']) ?></b>
                <span class="erp-muted"> / 안전 재고 <?= number_format($item['min_stock']) ?><?= smw_h($item['unit']) ?></span>
                <?php if ($item['stock'] <= $item['min_stock']): ?><strong class="ec-low">안전 재고 이하</strong><?php endif; ?>
            </p>
            <?php if ($v['manage'] && $item['active']): ?>
            <form method="post" class="ec-adjust" data-stock="<?= (int)$item['stock'] ?>">
                <?= erp_fields('adjust') ?>
                <input type="hidden" name="item_id" value="<?= $id ?>">
                <input type="hidden" name="version" value="<?= (int)$item['version'] ?>">
                <h3>기초 재고 등록 · 수량 조정</h3>
                <p class="erp-muted">실사 차이와 기초 재고만 입력하세요. 수주·발주는 해당 문서에서 처리합니다.</p>
                <div class="erp-row">
                    <label class="erp-field" hidden>구분
                        <select data-direction>
                            <option value="1">입고 (+)</option>
                            <option value="-1">출고 (−)</option>
                        </select>
                    </label>
                    <label class="erp-field"><span>증감 수량 <span data-sign>· 출고는 음수</span></span>
                        <input name="delta" type="number" min="-1000000" max="1000000" step="1" required placeholder="0" value="<?= (int)($old['delta'] ?? 0) ?: '' ?>">
                    </label>
                    <label class="erp-field ec-reason">조정 사유
                        <input name="reason" required maxlength="150" value="<?= smw_h(is_string($old['reason'] ?? null) ? $old['reason'] : '') ?>" placeholder="예) 기초 수량 등록 또는 실사 차이">
                    </label>
                    <button class="erp-btn primary">재고 조정</button>
                </div>
                <output aria-live="polite"></output>
            </form>
            <?php endif; ?>
        <?php elseif ($id): ?>
            <p role="alert">이 회사에서 조회할 품목을 찾을 수 없습니다.</p>
        <?php elseif ($v['manage']): ?>
            <p class="erp-muted">기초 재고를 등록하거나 수량을 조정하려면 품목을 선택하고 조회하세요.</p>
        <?php endif; endif; ?>
    </section>
    <section class="erp-panel ec-list">
        <?php erp_catalog_heading('입출고 내역', '품목·사유·담당자', ['in'=>'입고', 'out'=>'출고']); ?>
        <p class="erp-muted">최근 입출고 기록을 최대 500건까지 표시합니다.</p>
        <?php $moves = $id ? array_filter($v['moves'], fn($m) => (int)$m['item_id'] === $id) : $v['moves']; ?>
        <?php if (!$moves): ?>
            <p class="ec-empty">표시할 입출고 기록이 없습니다.</p>
        <?php else: ?>
            <table class="erp-table ec-table">
                <thead><tr><th>처리 일시</th><th>품목</th><th class="ec-num">증감</th><th class="ec-num">처리 후 재고</th><th>사유 / 문서</th><th>담당자</th></tr></thead>
                <tbody>
                <?php foreach ($moves as $m):
                    $i = $v['items'][$m['item_id']] ?? null;
                    $in = $m['delta'] > 0;
                    ?>
                    <tr data-state="<?= $in ? 'in' : 'out' ?>">
                        <th scope="row"><?= smw_h(substr($m['created_at'], 0, 16)) ?></th>
                        <td data-label="품목">
                            <?php if ($i): ?>
                                <a href="<?= smw_h(erp_url('stock', ['item_id' => $i['id']])) ?>"><?= smw_h($i['name']) ?></a><small><?= smw_h($i['code']) ?></small>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                        <td data-label="증감" class="ec-num <?= $in ? 'ec-plus' : 'ec-low' ?>"><?= $in ? '입고 +' : '출고 ' ?><?= number_format($m['delta']) ?></td>
                        <td data-label="처리 후 재고" class="ec-num"><?= number_format($m['balance']) ?><?= smw_h($i['unit'] ?? '') ?></td>
                        <td data-label="사유 / 문서"><?= smw_h($m['reason']) ?>
                            <?php if ($m['doc_id']): ?><a href="<?= smw_h(erp_url('docs', ['id' => $m['doc_id']])) ?>">문서 #<?= (int)$m['doc_id'] ?></a><?php endif; ?>
                        </td>
                        <td data-label="담당자"><?= smw_h($m['actor'] ?: '—') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <p class="ec-empty" hidden>조건에 맞는 항목이 없습니다.</p>
        <?php endif; ?>
    </section>
    <?php
}

function erp_team_access(array $v): void
{
    $roles = erp_roles();
    unset($roles['admin']);
    ?>
    <section class="erp-panel ec-list" id="erp-team">
        <?php erp_catalog_heading('사업자별 ERP 권한', '이름·아이디', ['assigned'=>'소속 직원', 'missing'=>'권한 미지정', 'unassigned'=>'미소속']); ?>
        <p class="erp-muted">현재 선택한 회사의 권한만 변경합니다. <a href="organization_admin.php">조직 관리</a>에서 회사 소속을 먼저 지정하세요.</p>
        <dl class="ec-roles">
            <div><dt>조회</dt><dd>거래 금액·재고 조회, 인쇄 및 CSV 저장</dd></div>
            <div><dt>실무</dt><dd>조회, 거래처·품목·문서 작성, 입출고 확정과 수금·지급</dd></div>
            <div><dt>승인 관리자</dt><dd>실무, 승인·반려, 재고 조정, 거래 취소와 이력 조회</dd></div>
        </dl>
        <?php if (!$v['users']): ?><p class="ec-empty">표시할 직원이 없습니다.</p>
        <?php else: ?>
        <table class="erp-table ec-table">
            <thead><tr><th>이름 / 아이디</th><th>직급</th><th>소속 여부</th><th>현재 권한</th><th>권한 변경</th></tr></thead>
            <tbody>
            <?php foreach ($v['users'] as $u):
                $role = $u['role'] ?: 'none';
                $assigned = (bool)$u['assigned'];
                ?>
                <tr data-state="<?= $assigned ? 'assigned' : 'unassigned' ?><?= $assigned && !$u['is_admin'] && $role==='none' ? ' missing' : '' ?>">
                    <th scope="row"><?= smw_h($u['nickname']) ?><small><?= smw_h($u['username']) ?></small></th>
                    <td data-label="직급"><?= smw_h($u['position']) ?></td>
                    <td data-label="소속 여부"><?= $assigned ? '소속' : '미소속' ?></td>
                    <td data-label="현재 권한"><?= $u['is_admin'] ? '포털 관리자' : ($assigned ? $roles[$role] : '접근 불가') ?></td>
                    <td data-label="권한 변경">
                        <?php if ($u['is_admin']): ?>전체 회사 관리
                        <?php elseif ($assigned || $role !== 'none'): ?>
                            <form method="post" class="erp-row ec-role">
                                <?= erp_fields('role') ?>
                                <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                <input type="hidden" name="previous_role" value="<?= smw_h($role) ?>">
                                <?php if ($assigned): ?>
                                    <select name="role" aria-label="<?= smw_h($u['nickname']) ?> ERP 권한">
                                        <?php foreach ($roles as $value => $label): ?>
                                            <option value="<?= $value ?>" <?= $value === $role ? 'selected' : '' ?>><?= $label ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button class="erp-btn" aria-label="<?= smw_h($u['nickname']) ?> 권한 저장">저장</button>
                                <?php else: ?>
                                    <input type="hidden" name="role" value="none">
                                    <button class="erp-btn danger">기존 <?= $roles[$role] ?> 권한 회수</button>
                                <?php endif; ?>
                            </form>
                        <?php else: ?>소속 지정 필요<?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p class="ec-empty" hidden>조건에 맞는 직원이 없습니다.</p>
        <?php endif; ?>
    </section>
    <?php
}
