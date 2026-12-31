<?php
require_once __DIR__.'/report_helpers.php';

function smw_meeting_date($date, string $fallback): string
{
    return is_string($date) && preg_match('/^([1-9]\d{3})-(\d{2})-(\d{2})$/D',$date,$p)
        && checkdate((int)$p[2], (int)$p[3], (int)$p[1]) ? $date : $fallback;
}

function smw_meeting_periods(mysqli $db, string $date, $basis): array
{
    return in_array($basis, ['previous_current','current_next'], true)
        ? smw_calculate_weekly_periods($date, $basis) : smw_weekly_periods($db, $date);
}

// Matches the existing weekly report policy. Portal administration alone does not expand it.
function smw_report_scope(array $user): string
{
    $uid = (int)$user['id'];
    return $user['position']==='사장' ? '1=1'
        : "(r.user_id=$uid OR r.user_id IN (SELECT target_id FROM user_relations WHERE viewer_id=$uid))";
}

function smw_meeting_dates(array $dates): string
{
    $label = static fn($d)=>date('n.j',strtotime($d)).'('.mb_substr('일월화수목금토',(int)date('w',strtotime($d)),1,'UTF-8').')';
    $parts = [];
    foreach (smw_date_runs($dates) as [$first,$last]) {
        $parts[] = $label($first).($last===$first?'':' – '.$label($last));
    }
    return implode(', ', $parts);
}

function smw_meeting_people(iterable $tasks, array $images, string $actualEnd): array
{
    $people=[];
    foreach ($tasks as $r) {
        $id=(int)$r['user_id'];
        $day=smw_weekday_task_info($r);
        $project=$day ? '현장 일지' : trim((string)$r['company_name']);
        $summary=$day['summary'] ?? trim((string)$r['plan_content']);
        $category=trim((string)($r['task_category']??'')) ?: '일반업무';
        $period=$r['target_date']<=$actualEnd?'actual':'plan';
        $people[$id] ??= ['name'=>$r['user_name'],'position'=>$r['position'],'actual'=>[],'plan'=>[],'images'=>[]];
        $key=serialize([$category,$day['group_key'] ?? $project,$summary]);
        $entry=&$people[$id][$period][$key];
        $entry ??= ['project'=>$project,'summary'=>$summary,'category'=>$category,'dates'=>[],'results'=>[],'ids'=>[],'comments'=>0];
        $entry['ids'][]=(int)$r['id'];
        $entry['comments']+=(int)$r['c_count'];
        $entry['dates'][]=$r['target_date'];
        smw_add_result_items($entry['results'],(string)$r['result_content'],$r['target_date']);
        unset($entry);
        foreach ($images[$r['id']]??[] as $img_path) {
            $people[$id]['images'][$period.'|'.$img_path]=['period'=>$period,'path' => $img_path,'title'=>$summary,'project'=>$project,'date'=>smw_meeting_dates([$r['target_date']])];
        }
    }
    foreach ($people as &$person) {
        $person['images']=array_values($person['images']);
        foreach (['actual','plan'] as $p) {
            foreach ($person[$p] as &$item) {
                $item['date']=smw_meeting_dates($item['dates']);
                foreach ($item['results'] as &$line) {
                    $line['date']=count($line['dates'])===count(array_unique($item['dates']))?'':smw_meeting_dates($line['dates']);
                    unset($line['dates']);
                }
                unset($line,$item['dates']);
                $item['results']=array_values($item['results']);
            }
            unset($item);
            $person[$p]=array_values($person[$p]);
        }
    }
    return array_values($people);
}
