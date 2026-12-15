<?php
/**
 * MyBB AI PressAgent - Full-Suite Native AI Forum Management Plugin for MyBB 1.8.x
 *
 * Features:
 * - Multi-provider LLM client (OpenAI, Anthropic Claude, Google Gemini, Groq, OpenRouter, Ollama)
 * - Auto-Reply & Support Bot (New threads, @mentions, or all posts; instant or queued via Task Manager)
 * - Knowledge Base (RAG) document retrieval grounded to your forum rules & FAQs
 * - AI Content Moderation & Spam Filter (Block, Queue for review, Smart threshold, or Log-only)
 * - Thread Summarizer widget with AJAX generation & database caching (`showthread.php` + `xmlhttp.php`)
 * - Scheduled & on-demand Discussion Topic Seeder (`inc/tasks/ai_pressagent.php`)
 * - Dedicated Admin CP Control Center (`Tools & Maintenance -> AI PressAgent`)
 *
 * @package MyBB AI PressAgent
 * @version 1.0.0
 * @license MIT
 */

if (!defined('IN_MYBB')) {
    die('Direct initialization of this file is not allowed.');
}

// Frontend Hooks
$plugins->add_hook('datahandler_post_validate_thread', 'ai_pressagent_validate_thread');
$plugins->add_hook('datahandler_post_validate_post', 'ai_pressagent_validate_post');
$plugins->add_hook('datahandler_post_insert_thread_end', 'ai_pressagent_after_insert_thread');
$plugins->add_hook('datahandler_post_insert_post_end', 'ai_pressagent_after_insert_post');
$plugins->add_hook('showthread_start', 'ai_pressagent_showthread');
$plugins->add_hook('xmlhttp', 'ai_pressagent_xmlhttp');
$plugins->add_hook('postbit', 'ai_pressagent_postbit_badge');

// Admin CP Hooks
if (defined('IN_ADMINCP')) {
    $plugins->add_hook('admin_tools_menu', 'ai_pressagent_admin_tools_menu');
    $plugins->add_hook('admin_tools_action_handler', 'ai_pressagent_admin_tools_action_handler');
    $plugins->add_hook('admin_tools_permissions', 'ai_pressagent_admin_tools_permissions');
}

/**
 * Standard MyBB plugin metadata.
 */
function ai_pressagent_info()
{
    return array(
        'name'          => 'MyBB AI PressAgent',
        'description'   => 'Full-suite native AI Forum Management Agent: multi-provider LLMs (OpenAI, Claude, Gemini, Groq, OpenRouter, Ollama), auto-replies with Knowledge Base RAG, spam/toxicity moderation, AJAX thread summaries, scheduled topic seeding, and Admin CP dashboard.',
        'website'       => 'https://github.com/alfredo811-gitm/bby-pressAgent',
        'author'        => 'AI PressAgent Contributors',
        'authorsite'    => 'https://github.com/alfredo811-gitm/bby-pressAgent',
        'version'       => '1.0.0',
        'compatibility' => '18*',
        'codename'      => 'ai_pressagent',
    );
}

/**
 * Check whether plugin database tables are installed.
 */
function ai_pressagent_is_installed()
{
    global $db;
    return $db->table_exists('ai_pressagent_logs');
}

/**
 * Install database schema, default bot user (optional), settings group, and scheduled task.
 */
function ai_pressagent_install()
{
    global $db;

    $collation = $db->build_create_table_collation();
    $prefix = TABLE_PREFIX;

    // 1. Audit & token usage log table
    if (!$db->table_exists('ai_pressagent_logs')) {
        $db->write_query("CREATE TABLE {$prefix}ai_pressagent_logs (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            feature VARCHAR(40) NOT NULL DEFAULT '',
            provider VARCHAR(40) NOT NULL DEFAULT '',
            model VARCHAR(100) NOT NULL DEFAULT '',
            fid INT UNSIGNED NOT NULL DEFAULT 0,
            tid INT UNSIGNED NOT NULL DEFAULT 0,
            pid INT UNSIGNED NOT NULL DEFAULT 0,
            prompt_tokens INT UNSIGNED NOT NULL DEFAULT 0,
            completion_tokens INT UNSIGNED NOT NULL DEFAULT 0,
            latency_ms INT UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'ok',
            details TEXT,
            created_at INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY idx_feature_created (feature, created_at)
        ) ENGINE=MyISAM{$collation};");
    }

    // 2. Knowledge Base (RAG) documents table
    if (!$db->table_exists('ai_pressagent_kb')) {
        $db->write_query("CREATE TABLE {$prefix}ai_pressagent_kb (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            title VARCHAR(200) NOT NULL DEFAULT '',
            tags VARCHAR(255) NOT NULL DEFAULT '',
            content MEDIUMTEXT,
            forums VARCHAR(255) NOT NULL DEFAULT 'all',
            priority TINYINT UNSIGNED NOT NULL DEFAULT 10,
            always_include TINYINT(1) NOT NULL DEFAULT 0,
            active TINYINT(1) NOT NULL DEFAULT 1,
            created_at INT UNSIGNED NOT NULL DEFAULT 0,
            updated_at INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY idx_active_priority (active, priority)
        ) ENGINE=MyISAM{$collation};");

        // Seed starter Knowledge Base entry
        $db->insert_query('ai_pressagent_kb', array(
            'title'          => 'Community Etiquette & Support Guidelines',
            'tags'           => 'rules, guidelines, support, help, welcome',
            'content'        => "1. Be respectful and constructive toward fellow members.\n2. Include steps to reproduce, error logs, and version details when asking for technical support.\n3. Do not post spam, unsolicited affiliate links, or personal credentials.",
            'forums'         => 'all',
            'priority'       => 20,
            'always_include' => 1,
            'active'         => 1,
            'created_at'     => TIME_NOW,
            'updated_at'     => TIME_NOW,
        ));
    }

    // 3. Moderation flags table
    if (!$db->table_exists('ai_pressagent_modflags')) {
        $db->write_query("CREATE TABLE {$prefix}ai_pressagent_modflags (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            tid INT UNSIGNED NOT NULL DEFAULT 0,
            pid INT UNSIGNED NOT NULL DEFAULT 0,
            fid INT UNSIGNED NOT NULL DEFAULT 0,
            uid INT UNSIGNED NOT NULL DEFAULT 0,
            username VARCHAR(120) NOT NULL DEFAULT '',
            subject VARCHAR(255) NOT NULL DEFAULT '',
            excerpt TEXT,
            score TINYINT UNSIGNED NOT NULL DEFAULT 0,
            categories VARCHAR(255) NOT NULL DEFAULT '',
            reason VARCHAR(500) NOT NULL DEFAULT '',
            decision VARCHAR(20) NOT NULL DEFAULT 'queue',
            status VARCHAR(20) NOT NULL DEFAULT 'open',
            created_at INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY idx_status_created (status, created_at)
        ) ENGINE=MyISAM{$collation};");
    }

    // 4. Cached Thread Summaries table
    if (!$db->table_exists('ai_pressagent_summaries')) {
        $db->write_query("CREATE TABLE {$prefix}ai_pressagent_summaries (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            tid INT UNSIGNED NOT NULL DEFAULT 0,
            summary MEDIUMTEXT,
            lastpost_ref INT UNSIGNED NOT NULL DEFAULT 0,
            updated_at INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_tid (tid)
        ) ENGINE=MyISAM{$collation};");
    }

    // 5. Background Job Queue table
    if (!$db->table_exists('ai_pressagent_queue')) {
        $db->write_query("CREATE TABLE {$prefix}ai_pressagent_queue (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            job_type VARCHAR(40) NOT NULL DEFAULT 'auto_reply',
            ref_tid INT UNSIGNED NOT NULL DEFAULT 0,
            ref_pid INT UNSIGNED NOT NULL DEFAULT 0,
            payload TEXT,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            last_error VARCHAR(500) NOT NULL DEFAULT '',
            created_at INT UNSIGNED NOT NULL DEFAULT 0,
            updated_at INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY idx_status_created (status, created_at)
        ) ENGINE=MyISAM{$collation};");
    }

    // Create or find dedicated AI Bot MyBB user account
    $botUid = ai_pressagent_ensure_bot_user();

    // Create Settings Group & Settings
    ai_pressagent_install_settings($botUid);

    // Register MyBB Scheduled Task (every 5 minutes)
    $taskCheck = $db->simple_select('tasks', 'tid', "file = 'ai_pressagent'", array('limit' => 1));
    if (!$db->fetch_array($taskCheck)) {
        require_once MYBB_ROOT . 'inc/functions_task.php';
        $newTask = array(
            'title'       => 'AI PressAgent Queue & Topic Seeder',
            'description' => 'Processes queued AI PressAgent auto-replies and runs scheduled discussion seeding.',
            'file'        => 'ai_pressagent',
            'minute'      => '*/5',
            'hour'        => '*',
            'day'         => '*',
            'month'       => '*',
            'weekday'     => '*',
            'enabled'     => 1,
            'logging'     => 1,
            'locked'      => 0,
        );
        $newTask['nextrun'] = fetch_next_run($newTask);
        $db->insert_query('tasks', $newTask);
    }
}

/**
 * Uninstall database tables, settings, templates, and scheduled task.
 */
function ai_pressagent_uninstall()
{
    global $db;

    $tables = array(
        'ai_pressagent_logs',
        'ai_pressagent_kb',
        'ai_pressagent_modflags',
        'ai_pressagent_summaries',
        'ai_pressagent_queue',
    );
    foreach ($tables as $table) {
        if ($db->table_exists($table)) {
            $db->drop_table($table);
        }
    }

    $db->delete_query('settings', "name LIKE 'ai_pressagent_%'");
    $db->delete_query('settinggroups', "name = 'ai_pressagent'");
    $db->delete_query('templates', "title LIKE 'ai_pressagent_%'");
    $db->delete_query('tasks', "file = 'ai_pressagent'");

    rebuild_settings();
}

/**
 * Activate plugin: install frontend templates & inject template variables into showthread.
 */
function ai_pressagent_activate()
{
    global $db;

    // Clean up any stale templates first
    $db->delete_query('templates', "title LIKE 'ai_pressagent_%'");

    $summaryBoxTpl = '<div id="ai-pressagent-summary-wrap" style="margin: 12px 0; border: 1px solid #cbd5e1; border-radius: 6px; background: #f8fafc; overflow: hidden;">
    <div style="display: flex; align-items: center; justify-content: space-between; padding: 9px 14px; background: linear-gradient(90deg, #0f172a, #1e293b); color: #f8fafc;">
        <div style="display: flex; align-items: center; gap: 8px; font-weight: 600; font-size: 13px;">
            <span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:#10b981;"></span>
            <span>AI PressAgent &middot; Thread Summary</span>
            <span id="ai-pressagent-summary-meta" style="font-weight:400;font-size:11px;color:#94a3b8;">{$ai_summary_meta}</span>
        </div>
        <div style="display: flex; gap: 8px;">
            <button type="button" id="ai-pressagent-btn-summarize" onclick="AIPressAgentSummarize({$thread[\'tid\']}, 0);" style="cursor:pointer;background:#2563eb;color:#ffffff;border:none;border-radius:4px;padding:4px 10px;font-size:12px;font-weight:600;">Summarize Thread</button>
            <button type="button" id="ai-pressagent-btn-refresh" onclick="AIPressAgentSummarize({$thread[\'tid\']}, 1);" style="cursor:pointer;background:#334155;color:#e2e8f0;border:1px solid #475569;border-radius:4px;padding:4px 10px;font-size:12px;">Refresh</button>
        </div>
    </div>
    <div id="ai-pressagent-summary-body" style="padding: 12px 16px; font-size: 13px; line-height: 1.55; color: #1e293b; display: {$ai_summary_display};">
        {$ai_summary_initial}
    </div>
</div>
<script type="text/javascript">
function AIPressAgentSummarize(tid, refresh) {
    var bodyEl = document.getElementById("ai-pressagent-summary-body");
    var metaEl = document.getElementById("ai-pressagent-summary-meta");
    var btnEl = document.getElementById("ai-pressagent-btn-summarize");
    if (!bodyEl) return;
    bodyEl.style.display = "block";
    bodyEl.innerHTML = "<em>Generating AI thread summary...</em>";
    if (btnEl) btnEl.disabled = true;

    var xhr = new XMLHttpRequest();
    var url = "{$mybb->settings[\'bburl\']}/xmlhttp.php?action=ai_pressagent_summarize&tid=" + encodeURIComponent(tid) + "&refresh=" + encodeURIComponent(refresh) + "&my_post_key=" + encodeURIComponent(my_post_key);
    xhr.open("POST", url, true);
    xhr.setRequestHeader("X-Requested-With", "XMLHttpRequest");
    xhr.onreadystatechange = function () {
        if (xhr.readyState !== 4) return;
        if (btnEl) btnEl.disabled = false;
        try {
            var data = JSON.parse(xhr.responseText);
            if (data && data.ok) {
                bodyEl.innerHTML = data.summary_html;
                if (metaEl) metaEl.textContent = data.cached ? "(Cached)" : "(Updated just now)";
            } else {
                bodyEl.innerHTML = "<span style=\"color:#dc2626;\">" + ((data && data.error) ? data.error : "Unable to summarize thread.") + "</span>";
            }
        } catch (e) {
            bodyEl.innerHTML = "<span style=\"color:#dc2626;\">Unexpected response while generating summary.</span>";
        }
    };
    xhr.send();
}
</script>';

    $db->insert_query('templates', array(
        'title'    => 'ai_pressagent_summary_box',
        'template' => $db->escape_string($summaryBoxTpl),
        'sid'      => -2,
        'version'  => '1800',
        'dateline' => TIME_NOW,
    ));

    require_once MYBB_ROOT . 'inc/adminfunctions_templates.php';
    find_replace_templatesets(
        'showthread',
        '#' . preg_quote('{$ratethread}') . '#i',
        '{$ratethread}{$ai_pressagent_summary_widget}'
    );

    // Re-enable scheduled task if present
    $db->update_query('tasks', array('enabled' => 1), "file = 'ai_pressagent'");
}

/**
 * Deactivate plugin: remove template variable injection and pause scheduled task.
 */
function ai_pressagent_deactivate()
{
    global $db;

    require_once MYBB_ROOT . 'inc/adminfunctions_templates.php';
    find_replace_templatesets(
        'showthread',
        '#' . preg_quote('{$ai_pressagent_summary_widget}') . '#i',
        '',
        0
    );

    $db->update_query('tasks', array('enabled' => 0), "file = 'ai_pressagent'");
}

// =========================================================================
// FRONTEND HOOK IMPLEMENTATIONS
// =========================================================================

/**
 * Hook: Validate new thread before insertion (AI Content Moderation).
 */
function ai_pressagent_validate_thread(&$posthandler)
{
    ai_pressagent_run_moderation_hook($posthandler, true);
}

/**
 * Hook: Validate reply post before insertion (AI Content Moderation).
 */
function ai_pressagent_validate_post(&$posthandler)
{
    ai_pressagent_run_moderation_hook($posthandler, false);
}

/**
 * Shared moderation routine for threads and posts.
 */
function ai_pressagent_run_moderation_hook(&$posthandler, $isThread)
{
    global $db, $mybb, $lang;

    if (empty($mybb->settings['ai_pressagent_enabled']) || empty($mybb->settings['ai_pressagent_mod_enabled'])) {
        return;
    }

    // Skip moderation for bot posts or exempted staff usergroups (Admins=4, SuperMods=3, Mods=6)
    $data = $posthandler->data;
    $uid = isset($data['uid']) ? (int)$data['uid'] : (int)$mybb->user['uid'];
    $botUid = isset($mybb->settings['ai_pressagent_bot_uid']) ? (int)$mybb->settings['ai_pressagent_bot_uid'] : 0;
    if ($botUid > 0 && $uid === $botUid) {
        return;
    }

    if (!empty($mybb->settings['ai_pressagent_mod_exempt_staff'])) {
        $ug = isset($mybb->user['usergroup']) ? (int)$mybb->user['usergroup'] : 0;
        if (in_array($ug, array(3, 4, 6), true)) {
            return;
        }
    }

    // Only check during actual submit, not draft saves
    if (!empty($data['savedraft'])) {
        return;
    }

    $fid = isset($data['fid']) ? (int)$data['fid'] : 0;
    require_once MYBB_ROOT . 'inc/plugins/ai_pressagent/llm_client.php';
    require_once MYBB_ROOT . 'inc/plugins/ai_pressagent/moderator.php';

    $llm = new AIPressAgent_LLM_Client($mybb->settings);
    $moderator = new AIPressAgent_Moderator($db, $llm, $mybb->settings);

    $userPostNum = isset($mybb->user['postnum']) ? (int)$mybb->user['postnum'] : 0;
    $subject = isset($data['subject']) ? (string)$data['subject'] : '';
    $message = isset($data['message']) ? (string)$data['message'] : '';
    $username = isset($data['username']) ? (string)$data['username'] : (isset($mybb->user['username']) ? (string)$mybb->user['username'] : 'Guest');

    $eval = $moderator->evaluateContent(array(
        'subject'      => $subject,
        'message'      => $message,
        'uid'          => $uid,
        'username'     => $username,
        'fid'          => $fid,
        'user_postnum' => $userPostNum,
    ));

    $threshold = isset($mybb->settings['ai_pressagent_mod_threshold'])
        ? (int)$mybb->settings['ai_pressagent_mod_threshold']
        : 65;

    if ($eval['score'] >= $threshold) {
        // Store flag for Admin CP inspection
        $posthandler->ai_pressagent_flag = array(
            'context' => array(
                'fid'      => $fid,
                'uid'      => $uid,
                'username' => $username,
                'subject'  => $subject,
                'message'  => $message,
            ),
            'result'  => $eval,
        );

        if ($eval['decision'] === 'block') {
            $moderator->recordModerationFlag($posthandler->ai_pressagent_flag['context'], $eval);
            if (isset($lang)) {
                $lang->load('ai_pressagent', false, true);
            }
            $errMsg = isset($lang->ai_pressagent_moderation_blocked)
                ? $lang->sprintf($lang->ai_pressagent_moderation_blocked, htmlspecialchars_uni($eval['reason']))
                : 'Your post was blocked by automated moderation: ' . htmlspecialchars_uni($eval['reason']);
            $posthandler->set_error($errMsg);
        } elseif ($eval['decision'] === 'queue') {
            // Route into MyBB's native unapproved moderation queue (`visible = 0`)
            $posthandler->ai_pressagent_force_queue = true;
        }
    }
}

/**
 * Hook: After a new thread is inserted into the database.
 */
function ai_pressagent_after_insert_thread(&$posthandler)
{
    global $db, $mybb;

    if (empty($mybb->settings['ai_pressagent_enabled'])) {
        return;
    }

    $tid = isset($posthandler->tid) ? (int)$posthandler->tid : 0;
    $pid = isset($posthandler->pid) ? (int)$posthandler->pid : 0;
    $data = $posthandler->data;
    $fid = isset($data['fid']) ? (int)$data['fid'] : 0;
    $uid = isset($data['uid']) ? (int)$data['uid'] : 0;

    // Handle queued moderation flag if triggered during validation
    if (!empty($posthandler->ai_pressagent_flag)) {
        require_once MYBB_ROOT . 'inc/plugins/ai_pressagent/llm_client.php';
        require_once MYBB_ROOT . 'inc/plugins/ai_pressagent/moderator.php';
        $llm = new AIPressAgent_LLM_Client($mybb->settings);
        $moderator = new AIPressAgent_Moderator($db, $llm, $mybb->settings);

        $ctx = $posthandler->ai_pressagent_flag['context'];
        $ctx['tid'] = $tid;
        $ctx['pid'] = $pid;
        $moderator->recordModerationFlag($ctx, $posthandler->ai_pressagent_flag['result']);

        if (!empty($posthandler->ai_pressagent_force_queue) && $tid > 0) {
            require_once MYBB_ROOT . 'inc/class_moderation.php';
            $mod = new Moderation();
            $mod->unapprove_threads(array($tid));
            return; // Do not auto-reply to unapproved spam threads
        }
    }

    // Trigger Auto-Reply if eligible
    ai_pressagent_dispatch_autoreply(array(
        'fid'           => $fid,
        'tid'           => $tid,
        'pid'           => $pid,
        'uid'           => $uid,
        'is_new_thread' => true,
        'message'       => isset($data['message']) ? (string)$data['message'] : '',
    ));
}

/**
 * Hook: After a new reply post is inserted into the database.
 */
function ai_pressagent_after_insert_post(&$posthandler)
{
    global $db, $mybb;

    if (empty($mybb->settings['ai_pressagent_enabled'])) {
        return;
    }

    $tid = isset($posthandler->tid) ? (int)$posthandler->tid : (isset($posthandler->data['tid']) ? (int)$posthandler->data['tid'] : 0);
    $pid = isset($posthandler->pid) ? (int)$posthandler->pid : 0;
    $data = $posthandler->data;
    $fid = isset($data['fid']) ? (int)$data['fid'] : 0;
    $uid = isset($data['uid']) ? (int)$data['uid'] : 0;

    if (!empty($posthandler->ai_pressagent_flag)) {
        require_once MYBB_ROOT . 'inc/plugins/ai_pressagent/llm_client.php';
        require_once MYBB_ROOT . 'inc/plugins/ai_pressagent/moderator.php';
        $llm = new AIPressAgent_LLM_Client($mybb->settings);
        $moderator = new AIPressAgent_Moderator($db, $llm, $mybb->settings);

        $ctx = $posthandler->ai_pressagent_flag['context'];
        $ctx['tid'] = $tid;
        $ctx['pid'] = $pid;
        $moderator->recordModerationFlag($ctx, $posthandler->ai_pressagent_flag['result']);

        if (!empty($posthandler->ai_pressagent_force_queue) && $pid > 0) {
            require_once MYBB_ROOT . 'inc/class_moderation.php';
            $mod = new Moderation();
            $mod->unapprove_posts(array($pid));
            return;
        }
    }

    ai_pressagent_dispatch_autoreply(array(
        'fid'           => $fid,
        'tid'           => $tid,
        'pid'           => $pid,
        'uid'           => $uid,
        'is_new_thread' => false,
        'message'       => isset($data['message']) ? (string)$data['message'] : '',
    ));
}

/**
 * Decide and dispatch AI auto-reply (either background queue or immediate inline execution).
 */
function ai_pressagent_dispatch_autoreply(array $context)
{
    global $db, $mybb;

    require_once MYBB_ROOT . 'inc/plugins/ai_pressagent/llm_client.php';
    require_once MYBB_ROOT . 'inc/plugins/ai_pressagent/knowledge_base.php';
    require_once MYBB_ROOT . 'inc/plugins/ai_pressagent/forum_assistant.php';

    $llm = new AIPressAgent_LLM_Client($mybb->settings);
    $kb = new AIPressAgent_KnowledgeBase($db);
    $assistant = new AIPressAgent_ForumAssistant($db, $llm, $kb, $mybb->settings);

    if (!$assistant->shouldReply($context)) {
        return;
    }

    $delivery = isset($mybb->settings['ai_pressagent_reply_delivery'])
        ? (string)$mybb->settings['ai_pressagent_reply_delivery']
        : 'queue';

    if ($delivery === 'instant') {
        $assistant->replyToThread((int)$context['tid'], (int)$context['pid']);
    } else {
        $assistant->enqueueJob('auto_reply', array(
            'tid' => (int)$context['tid'],
            'pid' => (int)$context['pid'],
            'fid' => (int)$context['fid'],
        ));
    }
}

/**
 * Hook: Render AI Thread Summary widget on `showthread.php`.
 */
function ai_pressagent_showthread()
{
    global $db, $mybb, $templates, $thread, $ai_pressagent_summary_widget;

    $ai_pressagent_summary_widget = '';

    if (empty($mybb->settings['ai_pressagent_enabled']) || empty($mybb->settings['ai_pressagent_summary_enabled'])) {
        return;
    }

    $minReplies = isset($mybb->settings['ai_pressagent_summary_min_replies'])
        ? (int)$mybb->settings['ai_pressagent_summary_min_replies']
        : 2;

    if (!isset($thread['tid']) || (int)$thread['replies'] < $minReplies) {
        return;
    }

    require_once MYBB_ROOT . 'inc/plugins/ai_pressagent/forum_assistant.php';

    $ai_summary_initial = '';
    $ai_summary_display = 'none';
    $ai_summary_meta = '';

    if ($db->table_exists('ai_pressagent_summaries')) {
        $q = $db->simple_select('ai_pressagent_summaries', '*', 'tid = ' . (int)$thread['tid'], array('limit' => 1));
        $row = $db->fetch_array($q);
        if ($row && trim((string)$row['summary']) !== '') {
            $ai_summary_initial = AIPressAgent_ForumAssistant::renderSummaryHtml($row['summary']);
            $ai_summary_display = 'block';
            $ai_summary_meta = '(Cached summary)';
        }
    }

    eval('$ai_pressagent_summary_widget = "' . $templates->get('ai_pressagent_summary_box') . '";');
}

/**
 * Hook: AJAX endpoint on `xmlhttp.php?action=ai_pressagent_summarize`.
 */
function ai_pressagent_xmlhttp()
{
    global $db, $mybb, $lang;

    if ($mybb->get_input('action') !== 'ai_pressagent_summarize') {
        return;
    }

    header('Content-Type: application/json; charset=utf-8');

    if (isset($lang)) {
        $lang->load('ai_pressagent', false, true);
    }

    if (empty($mybb->settings['ai_pressagent_enabled']) || empty($mybb->settings['ai_pressagent_summary_enabled'])) {
        echo json_encode(array('ok' => false, 'error' => 'AI Thread Summarizer is disabled.'));
        exit;
    }

    if (!verify_post_check($mybb->get_input('my_post_key'), true)) {
        echo json_encode(array('ok' => false, 'error' => 'Invalid security token (my_post_key). Refresh the page and try again.'));
        exit;
    }

    $tid = $mybb->get_input('tid', MyBB::INPUT_INT);
    $refresh = $mybb->get_input('refresh', MyBB::INPUT_INT) === 1;

    // Verify forum view permission for this thread before summarizing
    $thread = get_thread($tid);
    if (!$thread || (int)$thread['visible'] !== 1) {
        echo json_encode(array('ok' => false, 'error' => 'Thread not found.'));
        exit;
    }

    $forumPerms = forum_permissions((int)$thread['fid']);
    if (empty($forumPerms['canview']) || empty($forumPerms['canviewthreads'])) {
        echo json_encode(array('ok' => false, 'error' => 'You do not have permission to view this thread.'));
        exit;
    }

    // Only moderators/admins or registered users can force an uncached LLM refresh
    if ($refresh && (int)$mybb->user['uid'] <= 0) {
        $refresh = false;
    }

    require_once MYBB_ROOT . 'inc/plugins/ai_pressagent/llm_client.php';
    require_once MYBB_ROOT . 'inc/plugins/ai_pressagent/knowledge_base.php';
    require_once MYBB_ROOT . 'inc/plugins/ai_pressagent/forum_assistant.php';

    $llm = new AIPressAgent_LLM_Client($mybb->settings);
    $kb = new AIPressAgent_KnowledgeBase($db);
    $assistant = new AIPressAgent_ForumAssistant($db, $llm, $kb, $mybb->settings);

    $result = $assistant->summarizeThread($tid, $refresh);
    echo json_encode($result);
    exit;
}

/**
 * Hook: Add subtle "AI Forum Agent" badge under the bot user's title in `postbit`.
 */
function ai_pressagent_postbit_badge(&$post)
{
    global $mybb;

    if (empty($mybb->settings['ai_pressagent_enabled'])) {
        return;
    }

    $botUid = isset($mybb->settings['ai_pressagent_bot_uid']) ? (int)$mybb->settings['ai_pressagent_bot_uid'] : 0;
    if ($botUid > 0 && isset($post['uid']) && (int)$post['uid'] === $botUid) {
        $badge = '<div style="display:inline-block;margin-top:4px;padding:2px 7px;border-radius:10px;background:#0f172a;color:#38bdf8;font-size:10px;font-weight:700;letter-spacing:0.4px;">AI FORUM AGENT</div>';
        $post['usertitle'] = (isset($post['usertitle']) ? $post['usertitle'] . '<br />' : '') . $badge;
    }
}

// =========================================================================
// ADMIN CP HOOK IMPLEMENTATIONS
// =========================================================================

function ai_pressagent_admin_tools_menu(&$sub_menu)
{
    global $lang;
    $lang->load('ai_pressagent');

    $sub_menu['195'] = array(
        'id'    => 'ai_pressagent',
        'title' => $lang->ai_pressagent_menu,
        'link'  => 'index.php?module=tools-ai_pressagent',
    );
}

function ai_pressagent_admin_tools_action_handler(&$actions)
{
    $actions['ai_pressagent'] = array(
        'active' => 'ai_pressagent',
        'file'   => 'ai_pressagent.php',
    );
}

function ai_pressagent_admin_tools_permissions(&$admin_permissions)
{
    global $lang;
    $lang->load('ai_pressagent');
    $admin_permissions['ai_pressagent'] = $lang->ai_pressagent_perm;
}

// =========================================================================
// INSTALL HELPERS
// =========================================================================

/**
 * Ensure a dedicated MyBB user exists for the AI bot, or return existing UID.
 */
function ai_pressagent_ensure_bot_user()
{
    global $db;

    $botName = 'PressAgent';
    $q = $db->simple_select('users', 'uid', "username = '" . $db->escape_string($botName) . "'", array('limit' => 1));
    $existing = $db->fetch_array($q);
    if ($existing) {
        return (int)$existing['uid'];
    }

    require_once MYBB_ROOT . 'inc/datahandlers/user.php';
    $userhandler = new UserDataHandler('insert');

    $randomPass = md5(uniqid((string)mt_rand(), true)) . 'Aa1!';
    $userhandler->set_data(array(
        'username'        => $botName,
        'password'        => $randomPass,
        'password2'       => $randomPass,
        'email'           => 'ai-pressagent@localhost.invalid',
        'email2'          => 'ai-pressagent@localhost.invalid',
        'usergroup'       => 2, // Registered group
        'usertitle'       => 'AI Community Assistant',
        'regdate'         => TIME_NOW,
        'regip'           => my_inet_pton('127.0.0.1'),
        'options'         => array(
            'hideemail' => 1,
            'receivepms' => 0,
        ),
    ));

    if ($userhandler->validate_user()) {
        $info = $userhandler->insert_user();
        return isset($info['uid']) ? (int)$info['uid'] : 1;
    }

    return 1;
}

/**
 * Register all MyBB Settings for AI PressAgent.
 */
function ai_pressagent_install_settings($botUid = 1)
{
    global $db;

    $gid = (int)$db->insert_query('settinggroups', array(
        'name'        => 'ai_pressagent',
        'title'       => 'MyBB AI PressAgent Settings',
        'description' => 'Configure AI providers, auto-reply behavior, content moderation rules, thread summaries, and scheduled topic seeding.',
        'disporder'   => 65,
        'isdefault'   => 0,
    ));

    $settings = array(
        array(
            'name'        => 'ai_pressagent_enabled',
            'title'       => 'Enable AI PressAgent',
            'description' => 'Master switch to enable or pause all AI PressAgent features.',
            'optionscode' => 'yesno',
            'value'       => '1',
        ),
        array(
            'name'        => 'ai_pressagent_provider',
            'title'       => 'AI LLM Provider',
            'description' => 'Select which AI provider powers your forum agent.',
            'optionscode' => "select\nopenai=OpenAI (GPT-4o / GPT-4.1)\nanthropic=Anthropic (Claude)\ngemini=Google Gemini\ngroq=Groq (Fast Llama / Mixtral)\nopenrouter=OpenRouter (Multi-Model Gateway)\nollama=Local Ollama / Custom OpenAI-Compatible",
            'value'       => 'openai',
        ),
        array(
            'name'        => 'ai_pressagent_api_key',
            'title'       => 'Provider API Key',
            'description' => 'Enter the API key for your selected provider (leave blank if using local unauthenticated Ollama).',
            'optionscode' => 'text',
            'value'       => '',
        ),
        array(
            'name'        => 'ai_pressagent_model',
            'title'       => 'Model Name',
            'description' => 'Model identifier (e.g. <code>gpt-4o-mini</code>, <code>claude-3-5-haiku-latest</code>, <code>gemini-2.0-flash</code>, <code>llama-3.3-70b-versatile</code>). Leave empty to use provider default.',
            'optionscode' => 'text',
            'value'       => 'gpt-4o-mini',
        ),
        array(
            'name'        => 'ai_pressagent_base_url',
            'title'       => 'Custom API Base URL (Optional)',
            'description' => 'Optional custom endpoint override (e.g. <code>http://127.0.0.1:11434/v1</code> for Ollama or corporate proxy). Leave blank for official provider URL.',
            'optionscode' => 'text',
            'value'       => '',
        ),
        array(
            'name'        => 'ai_pressagent_temperature',
            'title'       => 'Sampling Temperature',
            'description' => 'Controls creativity vs determinism (0.0 to 1.5). Default: 0.5.',
            'optionscode' => 'text',
            'value'       => '0.5',
        ),
        array(
            'name'        => 'ai_pressagent_max_tokens',
            'title'       => 'Max Output Tokens',
            'description' => 'Maximum tokens per AI response. Default: 900.',
            'optionscode' => 'numeric',
            'value'       => '900',
        ),
        array(
            'name'        => 'ai_pressagent_timeout',
            'title'       => 'HTTP Timeout (Seconds)',
            'description' => 'Maximum time to wait for an AI provider response. Default: 30.',
            'optionscode' => 'numeric',
            'value'       => '30',
        ),
        array(
            'name'        => 'ai_pressagent_bot_uid',
            'title'       => 'AI Bot User ID (UID)',
            'description' => 'MyBB User ID that posts AI replies and seeded topics.',
            'optionscode' => 'numeric',
            'value'       => (string)(int)$botUid,
        ),
        array(
            'name'        => 'ai_pressagent_persona',
            'title'       => 'Agent System Persona & Instructions',
            'description' => 'Define the personality, tone, and boundaries of your MyBB AI assistant.',
            'optionscode' => 'textarea',
            'value'       => 'You are PressAgent, the official AI assistant for this MyBB community. Provide clear, accurate, friendly answers grounded in our forum guidelines and technical best practices.',
        ),
        array(
            'name'        => 'ai_pressagent_autoreply_enabled',
            'title'       => 'Enable Auto-Reply & Support Bot',
            'description' => 'Allow the AI agent to reply to new threads and @mentions.',
            'optionscode' => 'yesno',
            'value'       => '1',
        ),
        array(
            'name'        => 'ai_pressagent_autoreply_forums',
            'title'       => 'Auto-Reply Active Forums',
            'description' => 'Select which forums the AI bot monitors for auto-replies.',
            'optionscode' => 'forumselect',
            'value'       => '-1',
        ),
        array(
            'name'        => 'ai_pressagent_autoreply_mode',
            'title'       => 'Auto-Reply Trigger Mode',
            'description' => 'Choose when the AI agent replies to posts.',
            'optionscode' => "select\nthreads_and_mentions=New Threads + @Mentions (Recommended)\nnew_threads_only=First Post of New Threads Only\nmentions_only=Only When @Mentioned\nall_posts=Every Reply (Up to Per-Thread Cap)",
            'value'       => 'threads_and_mentions',
        ),
        array(
            'name'        => 'ai_pressagent_mention_keyword',
            'title'       => 'Custom @Mention Trigger',
            'description' => 'Additional trigger phrase (besides <code>@BotUsername</code> and <code>@AI</code>), e.g. <code>@support</code>.',
            'optionscode' => 'text',
            'value'       => '@support',
        ),
        array(
            'name'        => 'ai_pressagent_reply_delivery',
            'title'       => 'Auto-Reply Delivery Mode',
            'description' => 'Queue replies for background execution via MyBB Task Manager (recommended, zero page lag) or execute inline immediately.',
            'optionscode' => "select\nqueue=Background Queue via MyBB Task Manager (Recommended)\ninstant=Immediate Synchronous Reply",
            'value'       => 'queue',
        ),
        array(
            'name'        => 'ai_pressagent_max_replies_per_thread',
            'title'       => 'Max AI Replies Per Thread',
            'description' => 'Prevents runaway bot conversations in a single thread. Default: 5.',
            'optionscode' => 'numeric',
            'value'       => '5',
        ),
        array(
            'name'        => 'ai_pressagent_append_signature',
            'title'       => 'Append AI Disclosure Footer',
            'description' => 'Append a small note indicating the reply was generated by the AI Forum Agent.',
            'optionscode' => 'yesno',
            'value'       => '1',
        ),
        array(
            'name'        => 'ai_pressagent_mod_enabled',
            'title'       => 'Enable AI Content Moderation & Spam Filter',
            'description' => 'Scan incoming threads and posts for spam, phishing, harassment, and rule violations.',
            'optionscode' => 'yesno',
            'value'       => '1',
        ),
        array(
            'name'        => 'ai_pressagent_mod_action',
            'title'       => 'Moderation Enforcement Action',
            'description' => 'How to handle posts exceeding the risk score threshold.',
            'optionscode' => "select\nsmart=Smart Mode (Queue moderate risk, Block 88+ severe spam)\nqueue=Hold in MyBB Moderation Queue (Unapprove)\nblock=Reject Immediately with Error Message\nlog_only=Shadow Log Only (Never block or unapprove)",
            'value'       => 'smart',
        ),
        array(
            'name'        => 'ai_pressagent_mod_threshold',
            'title'       => 'Moderation Risk Score Threshold (0-100)',
            'description' => 'Minimum risk score (0-100) to flag a post. Default: 65.',
            'optionscode' => 'numeric',
            'value'       => '65',
        ),
        array(
            'name'        => 'ai_pressagent_mod_exempt_staff',
            'title'       => 'Exempt Administrators & Moderators from AI Scans',
            'description' => 'Skip AI moderation checks for Admins, Super Moderators, and Moderators.',
            'optionscode' => 'yesno',
            'value'       => '1',
        ),
        array(
            'name'        => 'ai_pressagent_mod_rules',
            'title'       => 'Custom Community Moderation Rules',
            'description' => 'Extra rules passed to the AI moderator (e.g. "Block crypto pump promotions and leaked software links").',
            'optionscode' => 'textarea',
            'value'       => 'Flag phishing links, unsolicited commercial spam, hate speech, personal attacks, and malware distribution.',
        ),
        array(
            'name'        => 'ai_pressagent_blocked_keywords',
            'title'       => 'Instant-Flag Blocked Keywords (Optional)',
            'description' => 'One phrase per line or comma-separated. Matching posts get instant 92+ risk score without spending API tokens.',
            'optionscode' => 'textarea',
            'value'       => '',
        ),
        array(
            'name'        => 'ai_pressagent_summary_enabled',
            'title'       => 'Enable AI Thread Summarizer Widget',
            'description' => 'Show the interactive "Summarize Thread" bar at the top of threads.',
            'optionscode' => 'yesno',
            'value'       => '1',
        ),
        array(
            'name'        => 'ai_pressagent_summary_min_replies',
            'title'       => 'Minimum Replies Before Showing Summary Button',
            'description' => 'Only show the AI summary widget on threads with at least this many replies. Default: 3.',
            'optionscode' => 'numeric',
            'value'       => '3',
        ),
        array(
            'name'        => 'ai_pressagent_seeder_enabled',
            'title'       => 'Enable Scheduled Discussion Topic Seeder',
            'description' => 'Automatically create engaging discussion starter threads on schedule via the background task.',
            'optionscode' => 'yesno',
            'value'       => '0',
        ),
        array(
            'name'        => 'ai_pressagent_seeder_forums',
            'title'       => 'Scheduled Topic Seeder Target Forums',
            'description' => 'Select specific forums where scheduled discussion threads can be posted.',
            'optionscode' => 'forumselect',
            'value'       => '',
        ),
        array(
            'name'        => 'ai_pressagent_seeder_hours',
            'title'       => 'Minimum Hours Between Scheduled Seeded Topics',
            'description' => 'Interval in hours between automatic topic creations. Default: 24.',
            'optionscode' => 'numeric',
            'value'       => '24',
        ),
        array(
            'name'        => 'ai_pressagent_seeder_themes',
            'title'       => 'Topic Seeder Theme Prompts (One Per Line)',
            'description' => 'Optional list of recurring prompts/themes randomly selected when seeding new threads.',
            'optionscode' => 'textarea',
            'value'       => "Weekly Community Check-in: What project are you working on?\nBest tips, workflows, or tools you discovered recently\nUnpopular opinions or constructive debates in our niche",
        ),
        array(
            'name'        => 'ai_pressagent_queue_batch',
            'title'       => 'Background Queue Batch Size',
            'description' => 'Maximum queued jobs processed per 5-minute task run. Default: 5.',
            'optionscode' => 'numeric',
            'value'       => '5',
        ),
    );

    foreach ($settings as $idx => $setting) {
        $setting['disporder'] = $idx + 1;
        $setting['gid'] = $gid;
        $setting['name'] = $db->escape_string($setting['name']);
        $setting['title'] = $db->escape_string($setting['title']);
        $setting['description'] = $db->escape_string($setting['description']);
        $setting['optionscode'] = $db->escape_string($setting['optionscode']);
        $setting['value'] = $db->escape_string($setting['value']);
        $db->insert_query('settings', $setting);
    }

    rebuild_settings();
}
