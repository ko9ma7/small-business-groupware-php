<?php
require_once __DIR__ . '/report_helpers.php';

// The editor sends one text node per line. Resolve UTF-8 byte offsets before
// returning a Unicode character position to the browser.
function smw_bareun_issues(array $response, string $text): array
{
    $issues = [];
    $cursor = 0;
    $helps = $response['helps'] ?? [];
    $walk = function ($blocks) use (&$walk, &$issues, &$cursor, $helps, $text): void {
        foreach ((array)$blocks as $block) {
            if (!is_array($block)) continue;
            $origin = $block['origin'] ?? '';
            $before = is_array($origin) ? ($origin['content'] ?? '') : $origin;
            $after = $block['revised'] ?? null;
            if (!is_string($before) || !is_string($after) || $before === '' || $after === $before
                || strpbrk($before . $after, "\r\n") !== false) {
                if (!empty($block['nested'])) $walk($block['nested']);
                continue;
            }
            $offset = is_array($origin) ? ($origin['begin_offset'] ?? $origin['beginOffset'] ?? null) : null;
            if (!is_int($offset) || $offset < $cursor || substr($text, $offset, strlen($before)) !== $before) {
                $offset = strpos($text, $before, $cursor);
                if ($offset === false || strpos($text, $before, $offset + strlen($before)) !== false) {
                    if (!empty($block['nested'])) $walk($block['nested']);
                    continue;
                }
            }
            $helpId = $block['revisions'][0]['help_id'] ?? $block['revisions'][0]['helpId'] ?? '';
            $issue = smw_spellcheck_issue($before, $after, (string)($helps[$helpId]['comment'] ?? ''));
            $issue['start'] = mb_strlen(substr($text, 0, $offset), 'UTF-8');
            $issues[] = $issue;
            $cursor = $offset + strlen($before);
        }
    };
    $walk($response['revised_blocks'] ?? $response['revisedBlocks'] ?? []);
    if (!$issues && $text !== $response['revised']) {
        $beforeLines = explode("\n", $text);
        $afterLines = explode("\n", str_replace("\r\n", "\n", $response['revised']));
        if (count($beforeLines) === count($afterLines)) {
            $start = 0;
            foreach ($beforeLines as $i => $before) {
                $after = $afterLines[$i];
                if (trim($before) !== '' && trim($after) !== '' && $before !== $after) {
                    $issue = smw_spellcheck_issue($before, $after, '교정문과 원문을 비교한 결과입니다.');
                    $issue['start'] = $start;
                    $issues[] = $issue;
                }
                $start += mb_strlen($before, 'UTF-8') + 1;
            }
        }
    }
    return $issues;
}
