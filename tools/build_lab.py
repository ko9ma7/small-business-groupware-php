"""Build a self-contained test folder without reading the live configuration or uploads."""
from pathlib import Path
from zipfile import ZipFile, ZIP_DEFLATED
import sys

root = Path(__file__).resolve().parents[1]
lab = root / 'tools' / 'lab'
pages = """
address_book admin admin_installation approval_draft approval_files module_options approval_list approval_process approval_workflow
audit_log board business_setup daily erp erp_core erp_schema erp_actions erp_documents erp_catalog erp_reports erp_workspace erp_review erp_monitor export_excel form_admin form_helpers form_catalog groupware_shell index
login logout portal_session messenger messenger_api organization_admin profile quick_report
report_helpers report_periods report_preset_api report_series schedule schedule_helpers
security series_actions series_dialog smw_extensions spellcheck_helpers spellcheck_api task_comment_api
task_history task_json_manager upload_image weekly_presentation weekly_report
""".split()


def portal_asset(asset):
    if not asset.is_file():
        return False
    if asset.suffix in ('.css','.js','.svg'):
        return True
    return (root/'assets'/'pdfjs') in asset.parents and (
        asset.suffix in ('.bcmap','.ttf','.pfb','.icc','.wasm')
        or asset.name.startswith('LICENSE') or asset.name == 'NOTICE.txt'
    )


def package(target):
    with ZipFile(target, 'x', ZIP_DEFLATED) as archive:
        def add(name, content):
            archive.writestr('smw-lab/' + name, content)
        for name in pages:
            page = (root / (name + '.php')).read_text(encoding='utf-8-sig')
            if name == 'portal_session':
                page = "<?php require_once __DIR__ . '/lab_gate.php';\n"
            page = page.replace('db_conn.php', 'lab_database.php')
            if name == 'daily':
                page = page.replace("'smw_daily_entry_", "location.pathname + ':smw_daily_entry_")
            if name == 'groupware_shell':
                page = page.replace('<strong><?= smw_h($identity', '<strong>테스트 · <?= smw_h($identity')
            if name == 'login':
                page = page.replace('<title>', '<title>테스트 · ')
                page = page.replace('class="bg-slate-100 min-h-screen flex ', 'class="bg-slate-100 min-h-screen flex flex-col ')
                start = page.index('>', page.index('<body')) + 1
                page = page[:start] + '<p style="color:#92400e;font-weight:700;margin:12px">테스트 전용 · 운영 계정 사용 금지</p>' + page[start:]
            add(name + '.php', page)
        for name in ('lab_gate.php', 'lab_database.php', 'lab_config.php'):
            add(name, (lab / name).read_bytes())
        schema = (root / 'install.sql').read_text(encoding='utf-8').strip()
        add('lab_schema.php', "<?php\nreturn <<<'SMWSQL'\n" + schema + "\nSMWSQL;\n")
        for asset in (root / 'assets').rglob('*'):
            if portal_asset(asset):
                add(asset.relative_to(root).as_posix(), asset.read_bytes())
        for folder in ('tasks','boards','documents'):
            add('uploads/' + folder + '/', b'')
        add('LICENSE', (root / 'LICENSE').read_bytes())
        archive.write(root / 'docs' / 'LAB.md', '테스트_설치안내.md')


if __name__ == '__main__':
    package(Path(sys.argv[1]))
