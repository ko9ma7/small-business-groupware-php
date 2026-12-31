"""FTP build for a sibling folder sharing smw database and attachments."""
from build_lab import root, pages, portal_asset
from zipfile import ZipFile, ZIP_DEFLATED
import sys

bootstrap = r"""<?php
ini_set('display_errors','0');
if (basename(__DIR__) !== 'smwww' || !is_file(dirname(__DIR__).'/smw/db_conn.php')) {
    exit('smwww 폴더를 기존 smw 폴더와 같은 위치에 올려 주세요.');
}
session_name('SMWSHARED');
session_set_cookie_params(['path'=>rtrim(dirname($_SERVER['SCRIPT_NAME']), '/').'/',
    'httponly'=>true,'samesite'=>'Lax','secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
session_start();

function shared_link($path) {
    return str_starts_with($path, 'uploads/') ? '../smw/'.$path : $path;
}

function shared_images($html) {
    return preg_replace('~(\bsrc\s*=\s*["\x27])uploads/~i', '$1../smw/uploads/', (string)$html);
}
"""

def shared(name):
    s = (root/(name+'.php')).read_text(encoding='utf-8-sig')
    s = s.replace('session_start();', "require_once __DIR__ . '/shared_session.php';")
    for old in ["include 'db_conn.php';","require_once 'db_conn.php';","require __DIR__ . '/db_conn.php';"]:
        s = s.replace(old, "require_once dirname(__DIR__) . '/smw/db_conn.php';")
    s = s.replace("__DIR__ . '/spellcheck_config.php'", "dirname(__DIR__) . '/smw/spellcheck_config.php'")
    if name in ('approval_process','approval_files'):
        s = s.replace("__DIR__ . '/uploads/documents/'", "dirname(__DIR__) . '/smw/uploads/documents/'")
    if name in ('daily','upload_image'):
        s = s.replace("$upload_dir = 'uploads/", "$upload_dir = dirname(__DIR__) . '/smw/uploads/")
        if name == 'upload_image':
            s = s.replace('"url" => $dest_path','"url" => "../smw/uploads/boards/" . basename($dest_path)')
        else:
            # Store the original relative path in MySQL, keep physical paths for rollback.
            s = s.replace('$file_stmt->bind_param("issi",', "$relative = 'uploads/tasks/' . $new_name;\n                    $file_stmt->bind_param(\"issi\",")
            s = s.replace('$org_name, $dest_path, $file_size', '$org_name, $relative, $file_size')
    if name == 'report_series':
        s = s.replace("unlink(__DIR__ . '/' . $path)", "unlink(dirname(__DIR__) . '/smw/' . $path)")
    for var in ["$file['file_path']", "$att['file_path']"]:
        s = s.replace('smw_h('+var+')','smw_h(shared_link('+var+'))')
    s = s.replace("'path' => $img_path", "'path' => shared_link($img_path)")
    for var in ["$post['content']", "$document['content']"]:
        s = s.replace('<?= '+var+' ?>','<?= shared_images('+var+') ?>')
    s = s.replace("htmlspecialchars($edit_data['content'] ?? '')","htmlspecialchars(shared_images($edit_data['content'] ?? ''))")
    s = s.replace("htmlspecialchars($edit_data['content'])","htmlspecialchars(shared_images($edit_data['content']))")
    if name == 'groupware_shell':
        s = s.replace('<strong><?= smw_h($identity', '<strong>운영 DB · <?= smw_h($identity')
    if name == 'login':
        s = s.replace('<title>', '<title>운영 DB 공유 · ',1)
    return s

def build_portal(target):
    """Standard upgrade. Never include database credentials, local files or uploads."""
    with ZipFile(target, 'x', ZIP_DEFLATED) as z:
        for page in pages:
            z.write(root/(page+'.php'),'smw/'+page+'.php')
        for asset in (root/'assets').rglob('*'):
            if portal_asset(asset):
                z.write(asset,'smw/'+asset.relative_to(root).as_posix())
        z.write(root/'LICENSE','smw/LICENSE')


if __name__ == '__main__':
    with ZipFile(sys.argv[1],'x',ZIP_DEFLATED) as z:
        z.writestr('smwww/shared_session.php', bootstrap)
        for page in pages:
            z.writestr('smwww/'+page+'.php',shared(page))
        for asset in (root/'assets').rglob('*'):
            if portal_asset(asset):
                z.write(asset,'smwww/'+asset.relative_to(root).as_posix())
        z.write(root/'LICENSE','smwww/LICENSE')
    if len(sys.argv) > 2:
        build_portal(sys.argv[2])
