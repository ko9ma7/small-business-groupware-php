"""Build a test-only tree. No credentials, active site files or uploads are read."""
import hashlib
import re
import secrets
import sys
from pathlib import Path
from zipfile import ZipFile, ZIP_DEFLATED
from build_lab import pages, root

prefix = 'smwtest6_'
template = root / 'tools' / 'snapshot'
schema = (root / 'install.sql').read_text(encoding='utf8')
tables = dict(re.findall(r'CREATE TABLE IF NOT EXISTS (\w+) (\(.*?\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;)', schema, re.S))
if len(tables) != schema.count('CREATE TABLE') or 'users' not in tables:
    raise ValueError('Incomplete schema')
identifiers = '|'.join(tables)
sql_table = re.compile(r'\b(FROM|JOIN|INTO|UPDATE|REFERENCES|TABLE(?:\s+IF\s+NOT\s+EXISTS)?)\s+(' + identifiers + r')\b', re.I)
qualified = re.compile(r'(?<![\w$])(' + identifiers + r')\.(?=\w|\*)')

def preview_page(name, text):
    # Transform SQL literals before deployment, never runtime values or user input.
    text = sql_table.sub(lambda m: m.group(1) + ' ' + prefix + m.group(2), text)
    text = qualified.sub(lambda m: prefix + m.group(0), text)
    text = text.replace("SHOW TABLES LIKE 'erp_events'", "SHOW TABLES LIKE 'smwtest6_erp_events'")
    text = text.replace("SHOW TABLES LIKE 'erp_roles'", "SHOW TABLES LIKE 'smwtest6_erp_roles'")
    if name == 'report_series':
        text = text.replace('DELETE FROM $table WHERE', 'DELETE FROM smwtest6_$table WHERE')
    if sql_table.search(text) or re.search(r'\b(?:FROM|INTO|UPDATE|JOIN|TABLE)\s+\$', text):
        raise ValueError('Unresolved table in ' + name)
    text = text.replace("session_start();", "require_once __DIR__ . '/preview_gate.php';")
    text = text.replace("db_conn.php", "preview_database.php")
    if name == 'daily':
        text = text.replace("'smw_daily_entry_", "location.pathname + ':smw_daily_entry_")
    if name == 'groupware_shell':
        text = text.replace('<strong><?= smw_h($identity', '<strong>테스트 · <?= smw_h($identity')
    if name == 'login':
        text = text.replace('<title>', '<title>테스트 · ', 1)
        end = text.index('>', text.index('<body')) + 1
        text = text[:end] + '<p style="position:absolute;top:0;color:#92400e;font-weight:700">테스트 사본 · 복제 당시 계정으로 로그인</p>' + text[end:]
    return text

def build(folder):
    folder.mkdir(parents=True,exist_ok=True)
    code = secrets.token_hex(12)
    with ZipFile(folder/'smwww-test.zip','x',ZIP_DEFLATED) as archive:
        def write(name,data):
            archive.writestr('smwww/'+name,data)
        for page in pages:
            text = (root/(page+'.php')).read_text(encoding='utf-8-sig')
            write(page+'.php', preview_page(page,text))
        for part in ['preview_install.php','preview_gate.php','preview_database.php']:
            text = (template/part).read_text(encoding='utf8')
            write(part,text.replace('__ACCESS_DIGEST__', hashlib.sha256(code.encode()).hexdigest()))
        definitions = ["<?php\nreturn [\n"]
        for table,columns in tables.items():
            ddl = 'CREATE TABLE IF NOT EXISTS ' + prefix + table + ' ' + columns
            ddl = sql_table.sub(lambda m: m.group(1) + ' ' + prefix + m.group(2), ddl)
            definitions.append("    '"+table+"' => <<<'DDL'\n"+ddl+"\nDDL,\n")
        write('preview_schema.php',''.join(definitions)+'];\n')
        for asset in (root/'assets').rglob('*'):
            if asset.is_file() and asset.suffix in ('.css','.js','.svg'):
                write(asset.relative_to(root).as_posix(),asset.read_bytes())
        for sub in ['tasks','documents','boards']:
            write('uploads/'+sub+'/',b'')
        write('LICENSE',(root/'LICENSE').read_bytes())
    with (folder/'entry-code.txt').open('x',encoding='utf-8') as f:
        f.write(code+'\n')
    # Release candidate is compiled independently from the original PHP sources.
    with ZipFile(folder/'smw-release-candidate.zip','x',ZIP_DEFLATED) as archive:
        for page in pages:
            archive.write(root/(page+'.php'),'site/'+page+'.php')
        for asset in (root/'assets').rglob('*'):
            if asset.is_file() and asset.suffix in ('.css','.js','.svg'):
                archive.write(asset,'site/'+asset.relative_to(root).as_posix())
        archive.write(root/'extension_schema.sql','upgrade/extension_schema.sql')
        archive.write(root/'docs'/'SNAPSHOT.md','README.md')
        archive.write(root/'LICENSE','LICENSE')
    print(len(tables),'tables,',len(pages),'app files')

if __name__=='__main__':
    build(Path(sys.argv[1]))
