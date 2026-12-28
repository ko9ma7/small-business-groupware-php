<link rel="stylesheet" href="assets/report-series.css?v=2">
<dialog id="series" aria-labelledby="series-title" data-token="<?= smw_h(smw_csrf_token()) ?>">
    <header><h2 id="series-title">기간 관리</h2><button type="button" autofocus id="series-close">닫기</button></header>
    <p id="series-note" role="status"></p>
    <div id="series-body" hidden>
        <div class="series-range">
            <label>시작일<input type="date" id="series-from"></label>
            <label>종료일<input type="date" id="series-to"></label>
            <button type="button" id="series-all">전체 기간</button>
        </div>
        <strong id="series-count" aria-live="polite"></strong>
        <div id="series-list"></div>
        <div class="series-change">
            <select id="series-field" aria-label="일괄 수정 항목">
                <option value="plan_content">업무 요약</option><option value="company_name">프로젝트/업체명</option>
            </select>
            <input id="series-value" aria-label="변경할 내용" placeholder="변경할 내용 입력">
        </div>
        <p>선택한 항목만 바뀝니다. 날짜별 상세 내용과 댓글, 첨부는 유지됩니다.</p>
        <footer><button type="button" id="series-delete">선택 삭제</button><button type="button" id="series-update">선택 수정</button></footer>
    </div>
</dialog>
<script src="assets/report-series.js"></script>
