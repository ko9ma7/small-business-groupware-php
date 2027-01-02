"""Verify the two FTP builds without opening any local credentials or user files."""
from hashlib import sha256
from pathlib import Path
import re
import sys
from tempfile import TemporaryDirectory
from zipfile import ZipFile

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'tools'))
from build_shared import build_portal


def check(target, sibling):
    folder = 'smwww/' if sibling else 'smw/'
    build_portal(target, sibling=sibling)
    with ZipFile(target) as archive:
        assert archive.testzip() is None
        files = {}
        for key in archive.namelist():
            assert key.startswith(folder)
            name = key[len(folder):]
            assert name not in files and '..' not in name
            assert not name.startswith(('uploads/', '.env', 'tools/'))
            assert not name.endswith(('.sql', 'db_conn.php', '_config.php'))
            files[name] = archive.read(key)
    assert ('shared_session.php' in files) == sibling
    assert (b"'/shared_session.php'" in files['portal_session.php']) == sibling
    assert b"'/portal_session.php'" in files['login.php']
    assert (b"'/smw/db_conn.php'" in files['login.php']) == sibling
    assert (b"'/smw/uploads/tasks/'" in files['daily.php']) == sibling
    assert b'login.css' in files['login.php'] and 'assets/login.css' in files
    assert 'admin_installation.php' in files
    manifest = files.pop('portal_manifest.php').decode()
    files.pop('LICENSE')
    assert f"'folder'=>'{folder[:-1]}'" in manifest
    contents = dict(re.findall(r"'([^']+)'=>'([0-9a-f]{64})'", manifest))
    assert contents.keys() == files.keys()
    for name, data in files.items():
        if name.endswith(('.css', '.js', '.php', '.svg')):
            data = data.replace(b'\r\n', b'\n')
        assert contents[name] == sha256(data).hexdigest(), name
    print(folder, len(files), 'files verified')


if __name__ == '__main__':
    with TemporaryDirectory() as tmp:
        check(Path(tmp) / 'shared.zip', True)
        check(Path(tmp) / 'standard.zip', False)
