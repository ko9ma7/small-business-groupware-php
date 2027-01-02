<link rel="stylesheet" href="assets/report-series.css?v=85">
<dialog id="series" aria-labelledby="series-title" data-token="<?= smw_h(smw_csrf_token()) ?>">
    <header><h2 id="series-title">기간 관리</h2><button type="button" autofocus id="series-close">닫기</button></header>
    <p id="series-note" role="status"></p>
    <div id="series-body" hidden>
        <div class="series-options" role="group" aria-label="빠른 선택">
            <button type="button" id="series-current">이 업무만</button>
            <button type="button" id="series-after">이 날짜부터</button>
            <button type="button" id="series-all">전체 기간</button>
        </div>
        <div class="series-range">
            <label>시작일<input type="date" id="series-from"></label>
            <label>종료일<input type="date" id="series-to"></label>
        </div>
        <div class="series-summary">
            <strong id="series-count" aria-live="polite"></strong>
            <button type="button" id="series-none">선택 해제</button>
        </div>
        <div id="series-list" role="group" aria-label="수정하거나 삭제할 업무"></div>
        <div class="series-change">
            <select id="series-field" aria-label="일괄 수정 항목">
                <option value="plan_content">업무 요약</option><option value="company_name">프로젝트/업체명</option>
            </select>
            <input id="series-value" aria-label="변경할 내용" placeholder="새 업무 요약 입력">
        </div>
        <p>수정할 때는 선택한 항목만 바뀝니다. 삭제하면 해당 업무의 댓글과 첨부도 사라집니다.</p>
        <footer><button type="button" id="series-delete">선택 삭제</button><button type="button" id="series-update">선택 수정</button></footer>
    </div>
</dialog>
<script src="assets/report-series.js?v=85"></script>
