<?php
/**
 * MyBB Scheduled Task: AI PressAgent Background Worker
 *
 * Processes queued AI auto-replies and runs scheduled discussion topic seeding.
 */

if (!defined('IN_MYBB')) {
    die('Direct initialization of this file is not allowed.');
}

function task_ai_pressagent($task)
{
    global $db, $mybb, $lang;

    if (isset($lang)) {
        $lang->load('ai_pressagent', false, true);
    }

    if (empty($mybb->settings['ai_pressagent_enabled'])) {
        add_task_log($task, 'AI PressAgent is currently disabled; skipped task execution.');
        return;
    }

    require_once MYBB_ROOT . 'inc/plugins/ai_pressagent/llm_client.php';
    require_once MYBB_ROOT . 'inc/plugins/ai_pressagent/knowledge_base.php';
    require_once MYBB_ROOT . 'inc/plugins/ai_pressagent/forum_assistant.php';

    $llm = new AIPressAgent_LLM_Client($mybb->settings);
    $kb = new AIPressAgent_KnowledgeBase($db);
    $assistant = new AIPressAgent_ForumAssistant($db, $llm, $kb, $mybb->settings);

    // 1. Process queued replies & jobs
    $batchSize = isset($mybb->settings['ai_pressagent_queue_batch'])
        ? max(1, min(25, (int)$mybb->settings['ai_pressagent_queue_batch']))
        : 5;
    $processedJobs = $assistant->processQueue($batchSize);

    // 2. Check scheduled auto-seeding
    $seededCount = 0;
    if (!empty($mybb->settings['ai_pressagent_seeder_enabled'])) {
        $intervalHours = isset($mybb->settings['ai_pressagent_seeder_hours'])
            ? max(1, (int)$mybb->settings['ai_pressagent_seeder_hours'])
            : 24;

        $targetForumSetting = isset($mybb->settings['ai_pressagent_seeder_forums'])
            ? trim((string)$mybb->settings['ai_pressagent_seeder_forums'])
            : '';

        if ($targetForumSetting !== '' && $targetForumSetting !== '-1') {
            $fids = array_values(array_filter(array_map('intval', explode(',', $targetForumSetting))));
            if (!empty($fids)) {
                $cutoff = TIME_NOW - ($intervalHours * 3600);
                $recentSeedQ = $db->simple_select(
                    'ai_pressagent_logs',
                    'COUNT(id) AS cnt',
                    "feature = 'topic_seeder' AND status = 'ok' AND created_at >= " . (int)$cutoff
                );
                $recentSeeds = (int)$db->fetch_field($recentSeedQ, 'cnt');

                if ($recentSeeds === 0) {
                    $pickedFid = $fids[array_rand($fids)];
                    $themesRaw = isset($mybb->settings['ai_pressagent_seeder_themes'])
                        ? trim((string)$mybb->settings['ai_pressagent_seeder_themes'])
                        : '';
                    $pickedTheme = '';
                    if ($themesRaw !== '') {
                        $lines = preg_split('/[\r\n]+/', $themesRaw, -1, PREG_SPLIT_NO_EMPTY);
                        if (!empty($lines)) {
                            $pickedTheme = trim($lines[array_rand($lines)]);
                        }
                    }

                    $seedRes = $assistant->seedDiscussionThread($pickedFid, $pickedTheme);
                    if (!empty($seedRes['ok'])) {
                        $seededCount++;
                    }
                }
            }
        }
    }

    $msg = isset($lang->ai_pressagent_task_ran)
        ? $lang->sprintf($lang->ai_pressagent_task_ran, $processedJobs, $seededCount)
        : "AI PressAgent processed {$processedJobs} queued item(s) and {$seededCount} scheduled topic(s).";

    add_task_log($task, $msg);
}
