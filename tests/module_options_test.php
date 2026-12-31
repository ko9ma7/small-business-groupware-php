<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../module_options.php';

function check_module(bool $pass, string $case): void
{
    if (!$pass) throw new RuntimeException($case);
}

$defaults = smw_module_parse([]);
check_module(count($defaults) === 8 && array_unique(array_values($defaults)) === ['on'], 'Existing portals keep all features');
$changed = smw_module_parse(['daily'=>'hidden', 'erp'=>'off']);
check_module(smw_module_from_storage(null) === $defaults, 'No stored settings');
check_module(smw_module_from_storage(['setting_value'=>json_encode($changed)]) === $changed, 'Stored modes round-trip');
check_module($changed['daily'] === 'hidden' && $changed['erp'] === 'off' && $changed['weekly'] === 'on', 'New modules are on by default');
check_module(smw_module_parse(array_reverse($changed), true) === $changed, 'Form order does not affect stored settings');
check_module(strlen(json_encode(array_fill_keys(array_keys($defaults), 'hidden'))) <= 255, 'Modes fit existing setting_value');

foreach ([null, 'off', ['erp'=>'off'], ['erp'=>null]+$defaults, ['daily'=>['on']]+$defaults,
    ['board'=>'yes']+$defaults, $defaults+['is_admin'=>'on']] as $bad) {
    try {
        smw_module_parse($bad, true);
        throw new RuntimeException('Malformed setting must not reach storage');
    } catch (InvalidArgumentException $expected) {}
}
foreach (['login.php','index.php','logout.php','admin.php','form_admin.php','organization_admin.php',
    'daily.php.bak','myerp.php'] as $page) {
    check_module(!smw_module_routes($page), 'Never redirect '.$page);
}
foreach ([
    'daily.php'=>'daily', 'task_history.php'=>'daily', 'report_preset_api.php'=>'daily', 'task_json_manager.php'=>'daily',
    'quick_report.php'=>'daily', 'spellcheck_api.php'=>'daily', 'weekly_presentation.php'=>'weekly',
    'export_excel.php'=>'weekly', 'approval_process.php'=>'approval', 'approval_list.php'=>'approval',
    'approval_draft.php'=>'approval', 'approval_files.php'=>'approval', 'erp.php'=>'erp', 'messenger_api.php'=>'messenger', 'messenger.php'=>'messenger',
    'board.php'=>'board', 'address_book.php'=>'people', 'schedule.php'=>'schedule',
] as $page=>$key) {
    check_module(smw_module_routes($page) === [$key], 'Disabled module must cover '.$page);
}
check_module(smw_module_routes('task_comment_api.php') === ['daily','weekly'], 'Comments are shared with meetings');
check_module(in_array('board', smw_module_routes('upload_image.php'), true), 'Board uploads stay available if daily is off');

$access = ['tab'=>'access'];
check_module(smw_module_erp_settings('GET', $access, []), 'Admin access settings stay available');
foreach (['role','policy'] as $action) {
    check_module(smw_module_erp_settings('POST', $access, compact('action')), 'Admin can update '.$action);
}
foreach (['post_doc','adjust','pay','role ',['role'],null] as $action) {
    check_module(!smw_module_erp_settings('POST', $access, compact('action')), 'Only administrative changes allowed');
}
check_module(!smw_module_erp_settings('POST', ['tab'=>'docs'], ['action'=>'role']), 'Wrong ERP tab');
check_module(!smw_module_erp_settings('GET', $access+['csv'=>'1'], []), 'Exports disabled even on settings tab');
echo "Portal module options passed\n";
